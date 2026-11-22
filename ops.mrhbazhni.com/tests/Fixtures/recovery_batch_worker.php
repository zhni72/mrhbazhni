<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Tests\Fixtures\RecoveryBatchFixture;
use Doctrine\DBAL\{DriverManager, Tools\DsnParser};

RecoveryBatchFixture::assertIsolated();
$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
$params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse((string) getenv('OPS_DATABASE_URL'));
$db = DriverManager::getConnection($params);
$db->executeStatement("SET time_zone = '+00:00'");
$service = RecoveryBatchFixture::service($db, $input['id']);
echo "READY\n"; flush();
if (trim((string) fgets(STDIN)) !== 'GO') exit(2);
try {
    $issue = $input['mode'] === 'generate' ? $service->issueInitial() : $service->regenerate($input['batch']);
    unset($issue); echo "SUCCESS\n";
} catch (App\Security\Mfa\OpsRecoveryBatchConflict|Symfony\Component\Security\Core\Exception\AccessDeniedException) {
    echo "REJECTED\n";
} catch (Throwable) { echo "ERROR\n"; }
$db->close();
