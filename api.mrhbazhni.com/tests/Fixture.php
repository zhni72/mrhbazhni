<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Mrhbazhni\ToursApi\Infrastructure\ConnectionFactory;
use Psr\Log\NullLogger;

final class Fixture
{
    public const ID = '123e4567-e89b-42d3-a456-426614174000';
    public const TOKEN = 'qa-only-not-a-real-credential-0123456789';
    public const READ_TOKEN = 'qa-read-only-not-a-real-credential-0123456';
    public const WRITE_TOKEN = 'qa-write-only-not-a-real-credential-123456';
    public const OTHER_TOKEN = 'qa-other-owner-not-a-real-credential-12345';
    public const LEGACY_TOKEN = 'qa-legacy-scope-not-a-real-credential-12345';

    public static function configure(): void
    {
        $entries = [];
        foreach ([[self::TOKEN, 'ops-qa', ['tours:read', 'provisioning:read', 'provisioning:write']],
            [self::READ_TOKEN, 'ops-qa', ['tours:read', 'provisioning:read']],
            [self::WRITE_TOKEN, 'ops-qa', ['provisioning:write']],
            [self::OTHER_TOKEN, 'other-qa', ['provisioning:read', 'provisioning:write']],
            [self::LEGACY_TOKEN, 'ops-qa', ['tours:provision']]] as [$token, $id, $scopes]) {
            $entries[] = ['service_id' => $id, 'token_sha256' => hash('sha256', $token), 'scopes' => $scopes];
        }
        self::environment('API_SERVICE_CREDENTIALS', json_encode($entries, JSON_THROW_ON_ERROR));
    }

    public static function environment(string $key, string $value): void
    {
        putenv($key.'='.$value); $_SERVER[$key] = $_ENV[$key] = $value;
    }

    public static function connection(): Connection
    {
        $url = $_SERVER['API_DATABASE_URL'] ?? '';
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['host'] ?? '', ['api-3a3-mariadb', 'api-3a3-mysql'], true)
            || ($parts['path'] ?? '') !== '/qa_3a3') throw new \RuntimeException('QA database isolation guard.');
        return (new ConnectionFactory())->create($url);
    }

    public static function migrate(Connection $db): void
    {
        require_once dirname(__DIR__).'/migrations/Version20261122000100.php';
        $migration = new \Mrhbazhni\ToursApi\Migrations\Version20261122000100($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
    }

    public static function tour(string $type = 'CLASSIC'): array
    {
        return ['id' => '9', 'operational_label' => 'QA operational label', 'type' => $type,
            'operational_status' => 'active', 'provisioning_state' => 'READY', 'product_id' => '17',
            'duration_minutes' => 90, 'min_capacity' => 1, 'max_capacity' => 9,
            'adult_price' => '55.00', 'child_price' => '27.50', 'currency' => 'EUR',
            'slots' => [], 'departures' => [], 'pickups' => [], 'revision' => 'rev_17', 'timezone' => 'Africa/Casablanca'];
    }
}
