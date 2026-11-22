<?php

declare(strict_types=1);

use App\Kernel;
use App\Tests\Fixtures\{RecoveryBatchFixture, RecoveryHttpFixture};
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\BackupCodeEvents;
use Symfony\Component\Clock\MockClock;

require dirname(__DIR__).'/bootstrap.php';

RecoveryBatchFixture::assertIsolated();
$input = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
$kernel = new Kernel('test', (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$container->set('clock', new MockClock(RecoveryHttpFixture::NOW));
$client = $container->get('test.client');
$client->setServerParameters(['HTTPS' => 'on', 'HTTP_HOST' => 'ops.example.invalid', 'REMOTE_ADDR' => $input['ip']]);
$client->disableReboot();
$csrf = RecoveryHttpFixture::prepare($client, $input['email']);
$container->get('event_dispatcher')->addListener(BackupCodeEvents::VALID, static function (): void {
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    if (trim((string) fgets(STDIN)) !== 'GO') throw new LogicException('QA barrier aborted.');
});
RecoveryHttpFixture::submit($client, $input['code'], $csrf);
$target = RecoveryHttpFixture::location($client);
if ($target === '/auth/recovery') {
    $client->request('GET', '/auth/recovery');
    if ($client->getResponse()->getStatusCode() !== 200) exit(3);
    $client->request('GET', '/auth/mfa-complete');
    if ($client->getResponse()->getStatusCode() !== 403) exit(4);
    fwrite(STDOUT, "RECOVERY\n");
} elseif ($target === '/mfa/challenge') {
    $client->request('GET', '/auth/recovery');
    if ($client->getResponse()->getStatusCode() === 200) exit(5);
    fwrite(STDOUT, "REJECTED\n");
} else {
    exit(6);
}
