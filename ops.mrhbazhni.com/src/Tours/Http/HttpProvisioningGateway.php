<?php

declare(strict_types=1);

namespace App\Tours\Http;

use App\Tours\{ProvisioningObservation, ProvisioningResult, ProvisioningState, TourOperationalData, TourType};
use App\Tours\Api\{ApiErrorCode, OperationState, ProvisioningCommand, SubmissionOutcome, ToursApiClient};
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class HttpProvisioningGateway
{
    private \Closure $actor;
    private ?SubmissionOutcome $lastOutcome = null;

    public function __construct(
        private readonly HttpToursConfiguration $configuration,
        private readonly ToursApiClient $api,
        private readonly FileProvisioningIntentJournal $journal,
        callable $actor,
    ) { $this->actor = \Closure::fromCallable($actor); }

    public function isAvailable(): bool { return $this->configuration->enabled && $this->journal->isAvailable(); }
    public function lastOutcome(): ?SubmissionOutcome { return $this->lastOutcome; }

    public function provision(TourOperationalData $tour, TourType $branch): ProvisioningResult
    {
        $this->lastOutcome = null;
        if (!$this->isAvailable()) return ProvisioningResult::BACKEND_UNAVAILABLE;
        if ($tour->type !== $branch || $branch === TourType::UNKNOWN) return ProvisioningResult::UNKNOWN_TYPE;
        try {
            $actor = ($this->actor)();
            if (!is_string($actor) || $actor === '') return ProvisioningResult::BACKEND_UNAVAILABLE;
            $authoritative = $this->api->tour($tour->id);
            if ($authoritative->data->type !== $branch) return ProvisioningResult::UNKNOWN_TYPE;
            if ($authoritative->data->provisioningState !== ProvisioningState::READY) return ProvisioningResult::NOT_READY;
            $outcome = $this->journal->withIntent($actor, $authoritative, function (ProvisioningCommand $command, bool $first): SubmissionOutcome {
                if (!$first) return $this->api->recover($command);
                $outcome = $this->api->submit($command);
                return $outcome->outcomeUnknown ? $this->api->recover($command) : $outcome;
            });
            $this->lastOutcome = $outcome;
        } catch (\Throwable) {
            return ProvisioningResult::BACKEND_UNAVAILABLE;
        }
        $id = $outcome->command->operationId;
        if ($outcome->outcomeUnknown) throw new ProvisioningObservation('unknown', $id, null, 'outcome_unknown');
        if ($outcome->operation !== null) {
            $refused = in_array($outcome->operation->state, [OperationState::FAILED, OperationState::REJECTED], true);
            throw new ProvisioningObservation($refused ? 'refused' : 'recorded', $id, $outcome->operation->state->value, $refused ? 'operation_refused' : 'operation_recorded');
        }
        $reason = match ($outcome->error) {
            ApiErrorCode::UNAUTHENTICATED => 'backend_authentication_unavailable',
            ApiErrorCode::FORBIDDEN => 'backend_authorization_refused',
            default => 'backend_unavailable',
        };
        throw new ProvisioningObservation('unavailable', $id, null, $reason);
    }
}
