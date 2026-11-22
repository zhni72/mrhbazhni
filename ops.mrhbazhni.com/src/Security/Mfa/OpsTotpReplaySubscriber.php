<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Psr\Clock\ClockInterface;
use App\Security\Audit\OpsAuthenticationAudit;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\{TotpCodeEvents, TwoFactorCodeEvent};
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class OpsTotpReplaySubscriber implements EventSubscriberInterface
{
    public const RETENTION_SECONDS = 120;

    public function __construct(
        private readonly OpsTotpCodeInput $input,
        private readonly OpsTotpReplayFingerprinter $fingerprinter,
        private readonly OpsTotpReplayRepository $repository,
        private readonly ClockInterface $clock,
        private readonly OpsAuthenticationAudit $audit,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [TotpCodeEvents::CHECK => ['onCheck', 1024], TotpCodeEvents::VALID => ['onValid', 1024]];
    }

    public function onCheck(TwoFactorCodeEvent $event): void
    {
        try {
            $this->input->requireCanonical($event->getCode());
            $this->userId($event);
        } catch (\Throwable) {
            throw new InvalidTwoFactorCodeException(InvalidTwoFactorCodeException::MESSAGE);
        }
    }

    public function onValid(TwoFactorCodeEvent $event): void
    {
        try {
            $code = $this->input->requireCanonical($event->getCode());
            $id = $this->userId($event);
            $fingerprint = $this->fingerprinter->fingerprint($id, $code);
            $now = $this->clock->now();
            $result = $this->repository->claim($id, $fingerprint, $now, $now->modify('+'.self::RETENTION_SECONDS.' seconds'));
            if ($result === OpsTotpReplayClaim::REUSED) $this->audit->replayRejected($id);
            if ($result !== OpsTotpReplayClaim::SUCCESS) throw new \RuntimeException('Replay claim rejected.');
        } catch (\Throwable) {
            // Identical authentication failure for invalid input, reuse, key and storage errors.
            throw new InvalidTwoFactorCodeException(InvalidTwoFactorCodeException::MESSAGE);
        }
    }

    private function userId(TwoFactorCodeEvent $event): string
    {
        $user = $event->getUser();
        if (!$user instanceof OpsTotpVerificationIdentity) throw new \InvalidArgumentException('Unsupported TOTP identity.');
        return $user->getOpsUserId();
    }
}
