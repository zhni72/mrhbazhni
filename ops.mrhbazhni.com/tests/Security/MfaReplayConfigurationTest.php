<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Mfa\OpsTotpReplaySubscriber;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\{TotpCodeEvents, TwoFactorCodeEvent};
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MfaReplayConfigurationTest extends KernelTestCase
{
    public function testEffectiveSubscriberAndMissingReplayKeyFailClosedWithoutConnecting(): void
    {
        // No process replay key is needed for an anonymous boot or CHECK validation.
        self::bootKernel();
        $events = self::getContainer()->get('event_dispatcher');
        foreach ([TotpCodeEvents::CHECK, TotpCodeEvents::VALID] as $name) {
            $ours = array_filter($events->getListeners($name), static fn($listener): bool =>
                is_array($listener) && $listener[0] instanceof OpsTotpReplaySubscriber);
            self::assertCount(1, $ours);
        }
        self::assertTrue(self::getContainer()->has('security.authenticator.two_factor.main'));
        $db = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertFalse($db->isConnected());
        try { $events->dispatch(new TwoFactorCodeEvent(MfaReplayFixture::identity(), '123456'), TotpCodeEvents::VALID); self::fail('Missing replay key must reject.'); }
        catch (InvalidTwoFactorCodeException $e) { self::assertSame('code_invalid', $e->getMessageKey()); }
        self::assertFalse($db->isConnected());
    }
}
