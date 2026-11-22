<?php

declare(strict_types=1);

namespace App\Tours;

use App\Security\Rbac\OpsPermission;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** Adapt the firewall's Request subject to the existing null-subject OPS voter. */
final class ToursRouteVoter extends Voter
{
    public function __construct(private readonly AccessDecisionManagerInterface $decisions) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Request
            && in_array($subject->attributes->get('_route'), ['ops_tours', 'ops_tour_show', 'ops_tour_provision'], true)
            && in_array($attribute, [OpsPermission::TOURS_VIEW->attribute(), OpsPermission::ORGANIZED_TRIPS_VIEW->attribute()], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        try {
            // Null subject is mandatory for OpsAuthorizationVoter; it retains every MFA/RBAC check.
            return $this->decisions->decide($token, [$attribute]);
        } catch (\Throwable) {
            return false;
        }
    }
}
