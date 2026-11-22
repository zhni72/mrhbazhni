<?php

declare(strict_types=1);

namespace App\Tours;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Application observation, not a business success and not a transport exception. */
#[Exclude]
final class ProvisioningObservation extends \RuntimeException
{
    public function __construct(
        public readonly string $kind,
        public readonly string $operationId,
        public readonly ?string $providerState,
        public readonly string $reason,
    ) {
        if (!in_array($kind, ['recorded', 'refused', 'unknown', 'unavailable'], true)
            || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $operationId)
            || ($providerState !== null && !in_array($providerState, ['PENDING','RUNNING','SUCCEEDED','REJECTED','FAILED'], true))
            || !in_array($reason, ['operation_recorded','operation_refused','outcome_unknown','backend_authentication_unavailable','backend_authorization_refused','backend_unavailable'], true)) {
            throw new \InvalidArgumentException('Invalid provisioning observation.');
        }
        parent::__construct(match ($kind) {
            'recorded' => 'Une intention distante est enregistrée. Aucun provisioning métier n’est confirmé ici. Référence : '.$operationId,
            'refused' => 'L’opération distante a été refusée ou a échoué sans provisioning confirmé. Référence : '.$operationId,
            'unknown' => 'L’issue de l’opération reste indéterminée. La même référence sera conservée pour la reprise : '.$operationId,
            'unavailable' => 'Le service distant est indisponible ou non autorisé. Aucune nouvelle intention automatique ne sera créée.',
        });
    }
}
