<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

final class ApiProblem extends \RuntimeException
{
    public function __construct(public readonly ErrorCode $reason, public readonly ?Operation $operation = null)
    {
        parent::__construct($reason->value);
    }
}
