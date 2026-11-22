<?php

declare(strict_types=1);

namespace App\Tests\Tours;

use App\Controller\OpsToursController;
use App\Security\Mfa\OpsMfaPage;
use App\Tours\{ClassicTourProvisioningBackend, OrganizedTripProvisioningBackend, ProvisioningObservation, TourCatalog, TourType};
use App\Tours\Api\{ApiErrorCode, ProvisioningCommand, ToursApiException};
use App\Tours\Http\{HttpClassicTourBackend, HttpOrganizedTripBackend, HttpTourCatalog};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};
use Twig\{Environment, Loader\FilesystemLoader, TwigFunction};

final class ToursHttpE2ETest extends TestCase
{
    private function operationCount(): int
    {
        $db = HttpE2EEnvironment::database();
        try { return (int)$db->fetchOne('SELECT COUNT(*) FROM provisioning_operations'); }
        finally { $db->close(); }
    }

    private function safe(string $text): void
    {
        foreach (['MRHBA_API_TOKEN','MRHBA_API_INVALID_TOKEN','MRHBA_API_READ_TOKEN'] as $key) {
            self::assertFalse(str_contains($text,HttpE2EEnvironment::required($key)),'No credential may be exposed.');
        }
        foreach (['api-3a4-provider','api-3a4-disabled','api-3a4-loss','SQLSTATE','/app/'] as $internal) self::assertFalse(str_contains($text,$internal),'No internal transport detail may be exposed.');
    }

    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__,2).'/templates'));
        $twig->addFunction(new TwigFunction('path',static fn(string $route,array $args=[]):string => '/tours'.(isset($args['tourId'])?'/'.$args['tourId']:'')));
        $twig->addFunction(new TwigFunction('csrf_token',static fn():string => ''));
        return $twig;
    }

    private function provision(array $context,string $tourId): ProvisioningObservation
    {
        try { $context['app']->provision($tourId); self::fail('An explicit application observation is required.'); }
        catch (ProvisioningObservation $observation) { $this->safe($observation->getMessage()); return $observation; }
    }

    public function testCatalogueDetailAndMissingTourUseRealLocalHTTP(): void
    {
        $context = HttpE2EEnvironment::context('read-qa');
        $view = $context['app']->listing();
        self::assertTrue($view['source_available']);
        self::assertSame([TourType::CLASSIC,TourType::ORGANIZED],array_map(static fn($row)=>$row['tour']->type,$view['rows']));
        self::assertSame('9',$context['app']->detail('9')['tour']->id);
        self::assertSame('10',$context['app']->detail('10')['tour']->id);
        $page = $context['api']->catalog(limit:1);
        self::assertCount(1,$page->items);self::assertNotNull($page->nextCursor);
        $next = $context['api']->catalog($page->nextCursor,1);
        self::assertSame(TourType::ORGANIZED,$next->items[0]->data->type);
        self::assertNull($next->nextCursor);
        self::assertNull($context['catalog']->find('999'));
        $this->safe($this->twig()->render('tours/index.html.twig',$view));
        try { $context['api']->tour('11'); self::fail('UNKNOWN must not become CLASSIC.'); }
        catch(ToursApiException $error) {self::assertSame(ApiErrorCode::INVALID_RESPONSE,$error->reason); $this->safe($error->getMessage());}
    }

    public function testDisabledSourceIsDisplayedWithoutTechnicalDetails(): void
    {
        $context = HttpE2EEnvironment::context('disabled-qa',HttpE2EEnvironment::required('API_E2E_DISABLED_URI'));
        $view = $context['app']->listing();
        self::assertFalse($view['source_available']); self::assertSame([],$view['rows']);
        $html = $this->twig()->render('tours/index.html.twig',$view);
        self::assertStringContainsString('source de données opérationnelles',$html); $this->safe($html);
    }

    public function testBearerMissingInvalidAndWrongScopeAreControlled(): void
    {
        $before = $this->operationCount();
        $base = HttpE2EEnvironment::required('MRHBA_API_BASE_URI');
        $bare = HttpClient::create()->request('GET',$base.'/v1/tours',['max_redirects'=>0,'timeout'=>3]);
        self::assertSame(401,$bare->getStatusCode()); $this->safe($bare->getContent(false));
        $invalid = HttpE2EEnvironment::context('invalid-qa',token:HttpE2EEnvironment::required('MRHBA_API_INVALID_TOKEN'));
        try {$invalid['api']->catalog();self::fail();}
        catch(ToursApiException $error){self::assertSame(ApiErrorCode::UNAUTHENTICATED,$error->reason);self::assertNull($error->getPrevious());$this->safe($error->getMessage());}
        $readOnly = HttpE2EEnvironment::context('scope-qa',token:HttpE2EEnvironment::required('MRHBA_API_READ_TOKEN'));
        self::assertCount(2,$readOnly['api']->catalog()->items);
        $observation = $this->provision($readOnly,'9');
        self::assertSame('unavailable',$observation->kind);
        self::assertSame('backend_authorization_refused',$observation->reason);
        self::assertSame($before,$this->operationCount());
    }

    public static function branches(): iterable {yield ['9'];yield ['10'];}

    #[DataProvider('branches')]
    public function testBothBranchesAdmitExactlyOneStableIntentAndConflictIsControlled(string $tourId): void
    {
        $context = HttpE2EEnvironment::context('branch-'.$tourId);
        $before = $this->operationCount();
        $observed = $this->provision($context,$tourId);
        self::assertSame('recorded',$observed->kind);self::assertSame('PENDING',$observed->providerState);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$observed->operationId);
        self::assertSame($before+1,$this->operationCount());
        $command = $context['gateway']->lastOutcome()->command;
        self::assertSame(['tour_id'=>$tourId,'expected_revision'=>'rev_17'],$command->body());
        $path = $command->path();
        self::assertSame(1,HttpE2EEnvironment::metrics('fixture','PUT',$path));
        $same = $context['api']->submit($command);self::assertFalse($same->outcomeUnknown);self::assertSame($observed->operationId,$same->operation->operationId);
        $conflict = $context['api']->submit(new ProvisioningCommand($command->operationId,$tourId,'rev_changed'));
        self::assertFalse($conflict->outcomeUnknown);self::assertSame(ApiErrorCode::OPERATION_ID_CONFLICT,$conflict->error);
        $puts = HttpE2EEnvironment::metrics('fixture','PUT',$path);
        $again = HttpE2EEnvironment::context('branch-'.$tourId,directory:$context['directory']);
        self::assertSame($observed->operationId,$this->provision($again,$tourId)->operationId);
        self::assertSame($puts,HttpE2EEnvironment::metrics('fixture','PUT',$path));
        self::assertSame($before+1,$this->operationCount());
    }

    public function testLostCommittedResponseIsRecoveredByGETSameIDAcrossProcesses(): void
    {
        $base = HttpE2EEnvironment::required('API_E2E_LOSS_URI');
        $context = HttpE2EEnvironment::context('loss-qa',$base);
        $before = $this->operationCount();
        $observed = $this->provision($context,'9');
        self::assertSame('recorded',$observed->kind);self::assertSame('PENDING',$observed->providerState);
        $path = $context['gateway']->lastOutcome()->command->path();
        self::assertSame(1,HttpE2EEnvironment::metrics('loss-proxy','PUT',$path));
        self::assertSame(1,HttpE2EEnvironment::metrics('loss-proxy','GET',$path));
        self::assertSame($before+1,$this->operationCount());
        $env = getenv();$env['MRHBA_API_INTENT_DIR']=$context['directory'];$env['MRHBA_API_BASE_URI']=$base;
        $process=proc_open([PHP_BINARY,__DIR__.'/http-reconnect.php','loss-qa','9'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
        self::assertIsResource($process);fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        self::assertSame(0,proc_close($process),'Reconnect process must terminate cleanly.');self::assertSame('',$stderr);
        $result=json_decode($output,true,flags:JSON_THROW_ON_ERROR);
        self::assertSame($observed->operationId,$result['operation_id']);
        self::assertSame('PENDING',$result['state']);
        self::assertSame(1,HttpE2EEnvironment::metrics('loss-proxy','PUT',$path));
        self::assertSame(2,HttpE2EEnvironment::metrics('loss-proxy','GET',$path));
        self::assertSame($before+1,$this->operationCount());
    }

    public function testUnknownOutcome404NeverGeneratesAnotherIDOrPUT(): void
    {
        $context=HttpE2EEnvironment::context('pre-send-crash');
        $id=$context['journal']->withIntent('pre-send-crash',$context['api']->tour('9'),static fn($command)=>$command->operationId);
        $before=$this->operationCount();
        $first=$this->provision($context,'9');$second=$this->provision($context,'9');
        self::assertSame('unknown',$first->kind);self::assertSame($id,$first->operationId);self::assertSame($id,$second->operationId);
        self::assertSame($before,$this->operationCount());
        self::assertSame(0,HttpE2EEnvironment::metrics('fixture','PUT','/v1/provisioning-operations/'.$id));
        self::assertSame(2,HttpE2EEnvironment::metrics('fixture','GET','/v1/provisioning-operations/'.$id));
    }

    public function testControllerRendersRecordedObservationWithoutPretendingBusinessSuccess(): void
    {
        $context=HttpE2EEnvironment::context('controller-qa');
        $csrf=$this->createMock(CsrfTokenManagerInterface::class);
        $csrf->expects(self::once())->method('isTokenValid')->willReturn(true);
        $controller=new OpsToursController($context['app'],new OpsMfaPage($this->twig()),$csrf);
        $response=$controller->provision(Request::create('/tours/9/provision','POST',['_csrf_token'=>bin2hex(random_bytes(16))]),'9');
        self::assertSame(202,$response->getStatusCode());
        self::assertStringContainsString('intention distante',$response->getContent());
        self::assertStringContainsString('Aucun provisioning métier',$response->getContent());$this->safe($response->getContent());
    }

    public function testExistingManageAuthorizationStillPrecedesMutation(): void
    {
        $context=HttpE2EEnvironment::context('denied-qa',manage:false);$before=$this->operationCount();
        try {$context['app']->provision('9');self::fail();}
        catch(AccessDeniedException){self::assertSame($before,$this->operationCount());self::assertSame([],glob($context['directory'].'/*.json'));}
    }

    public function testTestContainerUsesExplicitHTTPBindings(): void
    {
        $kernel=new \App\Kernel('test',false);$kernel->boot();
        try {
            $container=$kernel->getContainer();
            self::assertInstanceOf(HttpTourCatalog::class,$container->get(TourCatalog::class));
            self::assertInstanceOf(HttpClassicTourBackend::class,$container->get(ClassicTourProvisioningBackend::class));
            self::assertInstanceOf(HttpOrganizedTripBackend::class,$container->get(OrganizedTripProvisioningBackend::class));
            self::assertTrue($container->get(TourCatalog::class)->isAvailable());
        } finally {$kernel->shutdown();}
    }
}
