<?php

declare(strict_types=1);

namespace App\Tests\Tours;

use App\Tours\{ClassicTourProvisioningService, OrganizedTripProvisioningService, TourAccess, TourProvisioningFacade, ToursApplicationService};
use App\Tours\Api\ToursApiClient;
use App\Tours\Http\{FileProvisioningIntentJournal, HttpClassicTourBackend, HttpOrganizedTripBackend, HttpProvisioningGateway, HttpTourCatalog, HttpToursConfiguration, SymfonyToursApiTransport};
use Doctrine\DBAL\{Connection, DriverManager, Tools\DsnParser};
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class HttpE2EEnvironment
{
    public static function required(string $key): string
    {
        $value = getenv($key);
        if (!is_string($value) || $value === '') throw new \RuntimeException('Missing isolated E2E environment.');
        return $value;
    }

    public static function database(): Connection
    {
        $params = (new DsnParser(['mysql'=>'pdo_mysql']))->parse(self::required('API_E2E_DATABASE_URL'));
        if (($params['host'] ?? '') !== 'api-3a4-db' || ($params['dbname'] ?? '') !== 'qa_3a4') throw new \RuntimeException('E2E database isolation guard.');
        return DriverManager::getConnection($params);
    }

    public static function context(string $actor, ?string $base = null, ?string $token = null, ?string $directory = null, bool $manage = true): array
    {
        $directory ??= self::required('MRHBA_API_INTENT_DIR').'/'.bin2hex(random_bytes(8));
        if (!is_dir($directory)) mkdir($directory,0700,true);
        $config = new HttpToursConfiguration('test','1',$base ?? self::required('MRHBA_API_BASE_URI'),$token ?? self::required('MRHBA_API_TOKEN'),getenv('MRHBA_API_TIMEOUT') ?: '3',$directory);
        $api = new ToursApiClient(new SymfonyToursApiTransport($config));
        $journal = new FileProvisioningIntentJournal($config);
        $gateway = new HttpProvisioningGateway($config,$api,$journal,static fn()=> $actor);
        $catalog = new HttpTourCatalog($config,$api);
        $authorization = new class($manage) implements AuthorizationCheckerInterface {
            public function __construct(private bool $manage) {}
            public function isGranted(mixed $attribute, mixed $subject=null): bool {
                return $this->manage || !in_array($attribute, [
                    \App\Security\Rbac\OpsPermission::TOURS_MANAGE->attribute(),
                    \App\Security\Rbac\OpsPermission::ORGANIZED_TRIPS_MANAGE->attribute()],true);
            }
        };
        $classic = new HttpClassicTourBackend($gateway); $organized = new HttpOrganizedTripBackend($gateway);
        $app = new ToursApplicationService($catalog,new TourAccess($authorization),
            new TourProvisioningFacade(new ClassicTourProvisioningService($classic),new OrganizedTripProvisioningService($organized)));
        return compact('config','api','journal','gateway','catalog','app','directory');
    }

    public static function metrics(string $server, string $method, string $path): int
    {
        $count = 0;
        foreach (file('/qa/requests.ndjson',FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $row = json_decode($line,true,flags:JSON_THROW_ON_ERROR);
            if ($row['server'] === $server && $row['method'] === $method && $row['path'] === $path) ++$count;
        }
        return $count;
    }
}
