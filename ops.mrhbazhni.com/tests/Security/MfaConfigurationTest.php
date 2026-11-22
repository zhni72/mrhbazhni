<?php

declare(strict_types=1);

namespace App\Tests\Security;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MfaConfigurationTest extends KernelTestCase
{
    public function testMissingKeyAllowsBootButFailsOnCryptoWithoutFallback(): void
    {
        $previous = getenv('OPS_MFA_ENCRYPTION_KEY');
        $server = $_SERVER['OPS_MFA_ENCRYPTION_KEY'] ?? null;
        $env = $_ENV['OPS_MFA_ENCRYPTION_KEY'] ?? null;
        putenv('OPS_MFA_ENCRYPTION_KEY');
        unset($_SERVER['OPS_MFA_ENCRYPTION_KEY'], $_ENV['OPS_MFA_ENCRYPTION_KEY']);
        try {
            self::bootKernel();
            $cipher = self::getContainer()->get('test.ops_mfa_cipher');
            self::assertInstanceOf(\Symfony\Component\Security\Csrf\CsrfTokenManagerInterface::class,
                self::getContainer()->get('security.csrf.token_manager'));
            self::assertTrue(self::getContainer()->has('security.authenticator.two_factor.main'));
            try { $cipher->encrypt('1', 'SYNTHETICSEED'); self::fail('Missing MFA key must fail closed.'); }
            catch (\RuntimeException $exception) { self::assertSame('MFA cryptography is not configured.', $exception->getMessage()); }
        } finally {
            self::ensureKernelShutdown();
            if ($previous !== false) putenv('OPS_MFA_ENCRYPTION_KEY='.$previous);
            if ($server !== null) $_SERVER['OPS_MFA_ENCRYPTION_KEY'] = $server;
            if ($env !== null) $_ENV['OPS_MFA_ENCRYPTION_KEY'] = $env;
        }
    }
}
