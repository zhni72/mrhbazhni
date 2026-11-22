<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Security;

final readonly class ServicePrincipal
{
    public function __construct(public string $identity, private array $scopes) {}

    public function allows(string $scope): bool
    {
        return in_array($scope, $this->scopes, true)
            || (in_array($scope, ['provisioning:read', 'provisioning:write'], true)
                && in_array('tours:provision', $this->scopes, true));
    }
}
