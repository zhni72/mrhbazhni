<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use Symfony\Component\HttpFoundation\Request;

final class OpsRecoveryProof
{
    /** @var \WeakMap<Request, array{id: string, version: int, batch: string, code: string, consumed: bool}> */
    private \WeakMap $attempts;

    public function __construct()
    {
        $this->attempts = new \WeakMap();
    }

    public function expect(Request $request, OpsUser $user, string $batch, string $codeId): void
    {
        if (isset($this->attempts[$request])) throw new \LogicException('Duplicate recovery attempt.');
        $this->attempts[$request] = ['id' => $user->id, 'version' => $user->securityVersion, 'batch' => $batch, 'code' => $codeId, 'consumed' => false];
    }

    /** @return array{batch: string, code: string}|null */
    public function expectedMatch(Request $request, OpsUser $user): ?array
    {
        $entry = $this->attempts[$request] ?? null;
        return $entry !== null && !$entry['consumed'] && $this->matches($entry, $user)
            ? ['batch' => $entry['batch'], 'code' => $entry['code']] : null;
    }

    public function recordConsumption(Request $request, OpsUser $user): void
    {
        if ($this->expectedMatch($request, $user) === null) throw new \LogicException('Recovery attempt unavailable.');
        $entry = $this->attempts[$request];
        $entry['consumed'] = true;
        $this->attempts[$request] = $entry;
    }

    public function take(Request $request, OpsUser $user): bool
    {
        $entry = $this->attempts[$request] ?? null;
        unset($this->attempts[$request]);
        if ($entry === null) return false;
        if (!$entry['consumed'] || !$this->matches($entry, $user)) throw new \LogicException('Recovery proof unavailable.');
        return true;
    }

    private function matches(array $entry, OpsUser $user): bool
    {
        return $entry['id'] === $user->id && $entry['version'] === $user->securityVersion;
    }
}
