<?php

declare(strict_types=1);

namespace App\Tours\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Four relative resources only; no network implementation and no automatic retry. */
#[Exclude]
final class ToursApiClient
{
    public function __construct(
        private readonly ToursApiTransport $transport = new DisabledToursApiTransport(),
        private readonly TourResponseMapper $mapper = new TourResponseMapper(),
    ) {}

    public function catalog(?string $cursor = null, int $limit = 50): TourCatalogPage
    {
        try { WireFormat::cursor($cursor); }
        catch (ToursApiException) { throw new ToursApiException(ApiErrorCode::INVALID_REQUEST); }
        if ($limit < 1 || $limit > 100) throw new ToursApiException(ApiErrorCode::INVALID_REQUEST);
        $path = '/v1/tours?limit='.$limit.($cursor === null ? '' : '&cursor='.rawurlencode($cursor));
        $response = $this->call('GET', $path);
        if ($response->status !== 200) throw new ToursApiException($this->readError($response, null));
        $page = $this->mapper->page($response->body);
        if (count($page->items) > $limit) WireFormat::reject();
        return $page;
    }

    public function tour(string $tourId): AuthoritativeTour
    {
        try { WireFormat::id($tourId); }
        catch (ToursApiException) { throw new ToursApiException(ApiErrorCode::INVALID_REQUEST); }
        $response = $this->call('GET', '/v1/tours/'.$tourId);
        if ($response->status !== 200) throw new ToursApiException($this->readError($response, ApiErrorCode::TOUR_NOT_FOUND));
        $tour = $this->mapper->tour($response->body);
        if ($tour->data->id !== $tourId) WireFormat::reject();
        return $tour;
    }

    public function operation(string $operationId): ProvisioningOperation
    {
        try { WireFormat::operationId($operationId); }
        catch (ToursApiException) { throw new ToursApiException(ApiErrorCode::INVALID_REQUEST); }
        $response = $this->call('GET', '/v1/provisioning-operations/'.$operationId);
        if ($response->status !== 200) throw new ToursApiException($this->readError($response, ApiErrorCode::OPERATION_NOT_FOUND));
        $operation = ProvisioningOperation::fromArray($response->body);
        if ($operation->operationId !== $operationId) WireFormat::reject();
        return $operation;
    }

    public function submit(ProvisioningCommand $command): SubmissionOutcome
    {
        try {
            $response = $this->call('PUT', $command->path(), $command->body());
            if (in_array($response->status, [200, 201], true)) {
                $operation = ProvisioningOperation::fromArray($response->body);
                if (($response->status === 201 && $operation->state !== OperationState::PENDING)
                    || ($response->status === 200 && in_array($operation->state, [OperationState::REJECTED, OperationState::FAILED], true))) WireFormat::reject();
                return SubmissionOutcome::known($command, $operation);
            }
            [$error, $operation] = $this->error($response, true);
            if ($error === ApiErrorCode::OPERATION_NOT_FOUND) WireFormat::reject();
            if ($operation !== null) return SubmissionOutcome::known($command, $operation);
            return $response->status >= 500 ? SubmissionOutcome::uncertain($command, $error)
                : SubmissionOutcome::rejected($command, $error);
        } catch (ToursApiException $exception) {
            return SubmissionOutcome::uncertain($command, $exception->reason);
        } catch (\Throwable) {
            return SubmissionOutcome::uncertain($command, ApiErrorCode::INVALID_RESPONSE);
        }
    }

    public function recover(ProvisioningCommand $command): SubmissionOutcome
    {
        try {
            return SubmissionOutcome::known($command, $this->operation($command->operationId));
        } catch (ToursApiException $exception) {
            // Even a 404 can race an uncommitted first admission: keep the original identity.
            return SubmissionOutcome::uncertain($command, $exception->reason);
        } catch (\Throwable) {
            return SubmissionOutcome::uncertain($command, ApiErrorCode::INVALID_RESPONSE);
        }
    }

    private function call(string $method, string $path, ?array $body = null): ApiResponse
    {
        try { $response = $this->transport->request($method, $path, $body); }
        catch (ToursApiException $exception) { throw new ToursApiException($exception->reason); }
        catch (\Throwable) { throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE); }
        if (strtolower(trim(explode(';', $response->contentType, 2)[0])) !== 'application/json') WireFormat::reject();
        return $response;
    }

    /** @return array{ApiErrorCode, ?ProvisioningOperation} */
    private function error(#[\SensitiveParameter] ApiResponse $response, bool $allowOperation = false): array
    {
        $body = WireFormat::object($response->body, ['error'], $allowOperation ? ['operation'] : []);
        $error = WireFormat::object($body['error'], ['code']);
        $code = is_string($error['code']) ? ApiErrorCode::tryFrom($error['code']) : null;
        if ($code === null || $code === ApiErrorCode::INVALID_RESPONSE || $code->httpStatus() !== $response->status) WireFormat::reject();
        $operation = null;
        if (isset($body['operation'])) {
            if (!is_array($body['operation'])) WireFormat::reject();
            $operation = ProvisioningOperation::fromArray($body['operation']);
            if (!in_array($operation->state, [OperationState::REJECTED, OperationState::FAILED], true)
                || $operation->resultCode !== $code->value) WireFormat::reject();
        }
        return [$code, $operation];
    }

    private function readError(#[\SensitiveParameter] ApiResponse $response, ?ApiErrorCode $notFound): ApiErrorCode
    {
        [$code] = $this->error($response);
        if (!in_array($code, [ApiErrorCode::INVALID_REQUEST, ApiErrorCode::UNAUTHENTICATED,
            ApiErrorCode::FORBIDDEN, ApiErrorCode::BACKEND_UNAVAILABLE, $notFound], true)) WireFormat::reject();
        return $code;
    }
}
