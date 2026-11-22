<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Mfa\{OpsRecoveryCodeHasher, OpsRecoveryCodeRepository, OpsRecoveryLookupFingerprinter};
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class RecoveryLookupTest extends TestCase
{
    public function testFingerprintUsesDedicatedVersionedFramingAndBindsOwner(): void
    {
        $key = str_repeat("\x07", 32);
        $code = '0123456789ABCDEF0123456789ABCDEF';
        $lookup = new OpsRecoveryLookupFingerprinter(base64_encode($key));
        $expected = hash_hmac('sha256', "mrhbazhni:ops:recovery-code:v1\0\x00\x02"."12".hex2bin($code), $key, true);
        self::assertSame($expected, $lookup->fingerprint('12', $code));
        self::assertNotSame($expected, $lookup->fingerprint('13', $code));
        self::assertNotSame($expected, (new OpsRecoveryLookupFingerprinter(base64_encode(str_repeat("\x08", 32))))->fingerprint('12', $code));
        self::assertSame(1, OpsRecoveryLookupFingerprinter::KEY_VERSION);
    }

    public function testMissingOrInvalidKeyFailsClosed(): void
    {
        foreach ([null, '', base64_encode(str_repeat('a', 31)), str_repeat('?', 44)] as $key) {
            try {
                (new OpsRecoveryLookupFingerprinter($key))->fingerprint('1', str_repeat('A', 32));
                self::fail('Recovery lookup accepted a malformed key.');
            } catch (\RuntimeException $e) {
                self::assertSame('Recovery lookup is not configured.', $e->getMessage());
            }
        }
    }

    public function testAmbiguousLookupFailsClosed(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAllAssociative')->willReturn([
            ['id' => '1', 'batch_id' => str_repeat('a', 32)],
            ['id' => '2', 'batch_id' => str_repeat('a', 32)],
        ]);
        $repository = new OpsRecoveryCodeRepository($db, \App\Tests\Fixtures\RecoveryBatchFixture::hasher());
        $this->expectExceptionMessage('Recovery lookup unavailable.');
        $repository->findOnlineMatch('1', str_repeat("\x07", 32));
    }
}
