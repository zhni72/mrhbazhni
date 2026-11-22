<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Domain;

final readonly class ExecutionOutcome
{
    private function __construct(public string $state, public ?ErrorCode $code = null, public ?string $revision = null, public ?string $branch = null) {}
    public static function notExecuted(): self { return new self('NOT_EXECUTED'); }
    public static function running(string $branch): self { return new self('RUNNING', branch: $branch); }
    public static function unavailable(): self { return new self('UNAVAILABLE'); }
    public static function disabled(): self { return new self('DISABLED'); }
    public static function succeeded(string $revision): self { return new self('SUCCEEDED', revision: $revision); }
    public static function rejected(ErrorCode $code = ErrorCode::PROVISIONING_REJECTED): self { return new self('REJECTED', $code); }
    /** Only after the engine has proven rollback/no business effect and durably recorded failure. */
    public static function failed(): self { return new self('FAILED', ErrorCode::PROVISIONING_FAILED); }
}
