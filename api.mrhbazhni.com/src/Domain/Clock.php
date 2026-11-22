<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

interface Clock
{
    public function now(): \DateTimeImmutable;
}
