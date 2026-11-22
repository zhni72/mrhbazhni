<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

final readonly class Command
{
    public function __construct(public string $operationId, public string $tourId, public string $expectedRevision)
    {
        self::assertOperationId($operationId);
        self::assertTourId($tourId);
        if (!preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $expectedRevision)) throw new ApiProblem(ErrorCode::INVALID_REQUEST);
    }

    public static function parse(string $operationId, #[\SensitiveParameter] mixed $body): self
    {
        if (!is_array($body) || array_is_list($body) || count($body) !== 2
            || !isset($body['tour_id'], $body['expected_revision'])
            || !is_string($body['tour_id']) || !is_string($body['expected_revision'])) throw new ApiProblem(ErrorCode::INVALID_REQUEST);
        return new self($operationId, $body['tour_id'], $body['expected_revision']);
    }

    public static function assertOperationId(string $id): void
    {
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $id)) throw new ApiProblem(ErrorCode::INVALID_REQUEST);
    }

    public static function assertTourId(string $id): void
    {
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/D', $id)) throw new ApiProblem(ErrorCode::INVALID_REQUEST);
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode(['tour_id' => $this->tourId, 'expected_revision' => $this->expectedRevision], JSON_THROW_ON_ERROR));
    }
}
