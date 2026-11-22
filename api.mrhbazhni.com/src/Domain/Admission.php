<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

final readonly class Admission
{
    public function __construct(public bool $created, public Operation $operation) {}
}
