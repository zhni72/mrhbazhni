<?php

declare(strict_types=1);

namespace App\Tests\Tours;

use App\Security\Rbac\OpsPermission;
use App\Tours\{ClassicTourProvisioningBackend, ClassicTourProvisioningService, DisabledClassicTourBackend,
    DisabledOrganizedTripBackend, EmptyTourCatalog, OrganizedTripProvisioningBackend, OrganizedTripProvisioningService,
    ProvisioningResult, ProvisioningState, TourAccess, TourCatalog, TourOperationalData, TourProvisioningFacade,
    ToursApplicationService, ToursRouteVoter, TourType};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\{AccessDecisionManagerInterface, AuthorizationCheckerInterface};
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Yaml\Yaml;

final class TourProvisioningTest extends TestCase
{
    public function testRuntimeCatalogContainsNoInventedRecords(): void
    {
        $catalog = new EmptyTourCatalog();
        self::assertSame([], $catalog->all());
        self::assertNull($catalog->find('1'));
        self::assertFalse($catalog->isAvailable());
    }

    public static function types(): iterable
    {
        yield 'Classic' => [TourType::CLASSIC];
        yield 'Organized' => [TourType::ORGANIZED];
    }

    #[DataProvider('types')]
    public function testFacadeDispatchesExactlyOneDistinctBranch(TourType $type): void
    {
        $classic = $this->createMock(ClassicTourProvisioningBackend::class);
        $organized = $this->createMock(OrganizedTripProvisioningBackend::class);
        $selected = $type === TourType::CLASSIC ? $classic : $organized;
        $other = $type === TourType::CLASSIC ? $organized : $classic;
        $tour = new TourOperationalData('9', 'Operational reference', $type, provisioningState: ProvisioningState::READY);
        $selected->expects(self::once())->method('isAvailable')->willReturn(true);
        $selected->expects(self::once())->method('provision')->with($tour)->willReturn(ProvisioningResult::BACKEND_UNAVAILABLE);
        $other->expects(self::never())->method('isAvailable');
        $other->expects(self::never())->method('provision');
        self::assertSame(ProvisioningResult::BACKEND_UNAVAILABLE, $this->facade($classic, $organized)->provision($tour));
    }

    public function testUnknownTypeDoesNotFallBackToClassic(): void
    {
        $classic = $this->createMock(ClassicTourProvisioningBackend::class);
        $organized = $this->createMock(OrganizedTripProvisioningBackend::class);
        foreach ([$classic, $organized] as $backend) {
            $backend->expects(self::never())->method('isAvailable');
            $backend->expects(self::never())->method('provision');
        }
        $facade = $this->facade($classic, $organized);
        $tour = new TourOperationalData('1', 'Unclassified', provisioningState: ProvisioningState::READY);
        self::assertSame(ProvisioningResult::UNKNOWN_TYPE, $facade->provision($tour));
        self::assertSame(ProvisioningState::UNKNOWN, $facade->stateFor($tour));
        self::assertFalse($facade->canProvision($tour));
    }

    #[DataProvider('types')]
    public function testDisabledBackendCannotProvisionEvenAReadyTour(TourType $type): void
    {
        $tour = new TourOperationalData('2', 'Known operational reference', $type, provisioningState: ProvisioningState::READY);
        $facade = $this->facade(new DisabledClassicTourBackend(), new DisabledOrganizedTripBackend());
        self::assertSame(ProvisioningResult::BACKEND_UNAVAILABLE, $facade->provision($tour));
        self::assertSame(ProvisioningState::BACKEND_UNAVAILABLE, $facade->stateFor($tour));
        self::assertFalse($facade->canProvision($tour));
        self::assertSame(ProvisioningResult::BACKEND_UNAVAILABLE,
            $type === TourType::CLASSIC ? (new DisabledClassicTourBackend())->provision($tour) : (new DisabledOrganizedTripBackend())->provision($tour));
    }

    public static function unready(): iterable
    {
        foreach (self::types() as $name => [$type]) {
            foreach ([ProvisioningState::UNKNOWN, ProvisioningState::NOT_PROVISIONED, ProvisioningState::BACKEND_UNAVAILABLE] as $state) {
                yield $name.'/'.$state->value => [$type, $state];
            }
        }
    }

    #[DataProvider('unready')]
    public function testKnownTypeAndActiveStatusAreNotProvisioningProof(TourType $type, ProvisioningState $state): void
    {
        $classic = $this->createMock(ClassicTourProvisioningBackend::class);
        $organized = $this->createMock(OrganizedTripProvisioningBackend::class);
        foreach ([$classic, $organized] as $backend) {
            $backend->method('isAvailable')->willReturn(true);
            $backend->expects(self::never())->method('provision');
        }
        $tour = new TourOperationalData('3', 'Known reference', $type, operationalStatus: 'active', provisioningState: $state, productId: '1912');
        $facade = $this->facade($classic, $organized);
        self::assertSame($state, $facade->stateFor($tour));
        self::assertFalse($facade->canProvision($tour));
        self::assertSame(ProvisioningResult::NOT_READY, $facade->provision($tour));
    }

    #[DataProvider('types')]
    public function testEachServiceRejectsTheOtherType(TourType $type): void
    {
        $tour = new TourOperationalData('4', 'Reference', $type);
        if ($type === TourType::CLASSIC) {
            $backend = $this->createMock(OrganizedTripProvisioningBackend::class);
            $backend->expects(self::never())->method('isAvailable');
            $backend->expects(self::never())->method('provision');
            $service = new OrganizedTripProvisioningService($backend);
        } else {
            $backend = $this->createMock(ClassicTourProvisioningBackend::class);
            $backend->expects(self::never())->method('isAvailable');
            $backend->expects(self::never())->method('provision');
            $service = new ClassicTourProvisioningService($backend);
        }
        self::assertSame(ProvisioningResult::UNKNOWN_TYPE, $service->provision($tour));
    }

    #[DataProvider('types')]
    public function testBackendExceptionsBecomeControlledRefusals(TourType $type): void
    {
        $classic = $this->createMock(ClassicTourProvisioningBackend::class);
        $organized = $this->createMock(OrganizedTripProvisioningBackend::class);
        $selected = $type === TourType::CLASSIC ? $classic : $organized;
        $other = $type === TourType::CLASSIC ? $organized : $classic;
        $other->expects(self::never())->method('isAvailable');
        $other->expects(self::never())->method('provision');
        $selected->method('isAvailable')->willReturn(true);
        $selected->expects(self::once())->method('provision')->willThrowException(new \RuntimeException('secret DSN /private/server'));
        $facade = $this->facade($classic, $organized);
        $result = $facade->provision(new TourOperationalData('5', 'Reference', $type, provisioningState: ProvisioningState::READY));
        self::assertSame(ProvisioningResult::BACKEND_UNAVAILABLE, $result);
        self::assertSame(503, $result->httpStatus());
        self::assertStringNotContainsString('secret', $result->message());
    }

    public function testAvailabilityExceptionCannotEnableTheButton(): void
    {
        $classic = $this->createMock(ClassicTourProvisioningBackend::class);
        $classic->method('isAvailable')->willThrowException(new \RuntimeException('internal'));
        $classic->expects(self::never())->method('provision');
        $facade = $this->facade($classic, new DisabledOrganizedTripBackend());
        $tour = new TourOperationalData('6', 'Reference', TourType::CLASSIC, provisioningState: ProvisioningState::READY);
        self::assertFalse($facade->canProvision($tour));
        self::assertSame(ProvisioningState::BACKEND_UNAVAILABLE, $facade->stateFor($tour));
        self::assertSame(ProvisioningResult::BACKEND_UNAVAILABLE, $facade->provision($tour));
    }

    public function testAuthorizationPrecedesCatalogAndMutation(): void
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturn(false);
        $catalog = $this->createMock(TourCatalog::class);
        $catalog->expects(self::never())->method('all');
        $catalog->expects(self::never())->method('find');
        $app = new ToursApplicationService($catalog, new TourAccess($authorization),
            $this->facade(new DisabledClassicTourBackend(), new DisabledOrganizedTripBackend()));
        $this->expectException(AccessDeniedException::class);
        $app->provision('1');
    }

    public static function invalidIds(): iterable
    {
        foreach (['0', '-1', '01', '1 OR 1=1', 'abc', '999999999999999999999'] as $id) yield $id => [$id];
    }

    #[DataProvider('invalidIds')]
    public function testOperationalIdentityIsNotAnUnvalidatedRouteOrPayload(string $id): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TourOperationalData($id, 'Reference');
    }

    public function testInvalidTypeCannotBeCoercedToClassic(): void
    {
        $this->expectException(\TypeError::class);
        new TourOperationalData('1', 'Reference', 'classic');
    }

    public function testFirewallAdapterDelegatesToExistingPermissionWithNullSubject(): void
    {
        $token = $this->createStub(TokenInterface::class);
        $decisions = $this->createMock(AccessDecisionManagerInterface::class);
        $attribute = OpsPermission::ORGANIZED_TRIPS_VIEW->attribute();
        $decisions->expects(self::once())->method('decide')->with($token, [$attribute])->willReturn(true);
        $request = Request::create('/tours'); $request->attributes->set('_route', 'ops_tours');
        $voter = new ToursRouteVoter($decisions);
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $request, [$attribute]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, [$attribute]));
        $request->attributes->set('_route', 'ops_rbac_admin');
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, $request, [$attribute]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, $request, ['ROLE_OPS_USER']));
    }

    public function testFirewallAdapterCannotGrantWhenExistingPermissionCheckFails(): void
    {
        $decisions = $this->createMock(AccessDecisionManagerInterface::class);
        $decisions->expects(self::once())->method('decide')->willThrowException(new \RuntimeException('unavailable'));
        $request = Request::create('/tours'); $request->attributes->set('_route', 'ops_tours');
        self::assertSame(VoterInterface::ACCESS_DENIED, (new ToursRouteVoter($decisions))->vote(
            $this->createStub(TokenInterface::class), $request, [OpsPermission::TOURS_VIEW->attribute()]));
    }

    public function testBindingsAndSingleRouteRuleAreFailClosedWithoutNewPermissions(): void
    {
        $root = dirname(__DIR__, 2);
        $services = Yaml::parseFile($root.'/config/services.yaml')['services'];
        self::assertSame(EmptyTourCatalog::class, $services[TourCatalog::class]['alias']);
        self::assertSame(DisabledClassicTourBackend::class, $services[ClassicTourProvisioningBackend::class]['alias']);
        self::assertSame(DisabledOrganizedTripBackend::class, $services[OrganizedTripProvisioningBackend::class]['alias']);
        $rules = Yaml::parseFile($root.'/config/packages/security.yaml')['security']['access_control'];
        $ours = array_values(array_filter($rules, static fn ($r) => str_starts_with($r['path'], '^/tours')));
        self::assertCount(1, $ours);
        self::assertSame(['OPS_PERMISSION_TOURS_VIEW', 'OPS_PERMISSION_ORGANIZED_TRIPS_VIEW'], $ours[0]['roles']);
        self::assertSame(['GET', 'HEAD', 'POST'], $ours[0]['methods']);
        self::assertSame(['path' => '^/', 'roles' => 'ROLE_OPS_MFA_COMPLETE'], end($rules));
        $files = [...glob($root.'/src/Tours/*.php'), $root.'/src/Controller/OpsToursController.php'];
        foreach ($files as $file) {
            $source = file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('/wp-load|wc_get_product|wpdb|mysqli|HttpClient|https?:\\/\\/|beginTransaction|INSERT INTO|UPDATE .*SET|DELETE FROM/', $source);
        }
        self::assertCount(3, ProvisioningResult::cases());
    }

    private function facade(ClassicTourProvisioningBackend $classic, OrganizedTripProvisioningBackend $organized): TourProvisioningFacade
    {
        return new TourProvisioningFacade(new ClassicTourProvisioningService($classic), new OrganizedTripProvisioningService($organized));
    }
}
