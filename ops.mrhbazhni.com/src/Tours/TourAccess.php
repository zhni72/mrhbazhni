<?php

declare(strict_types=1);

namespace App\Tours;

use App\Security\Rbac\OpsPermission;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class TourAccess
{
    public function __construct(private readonly AuthorizationCheckerInterface $authorization) {}

    public function requireListing(): void
    {
        if (!$this->granted(OpsPermission::TOURS_VIEW) && !$this->granted(OpsPermission::ORGANIZED_TRIPS_VIEW)) {
            throw new AccessDeniedException('Access denied.');
        }
    }

    public function canView(TourOperationalData $tour): bool
    {
        return match ($tour->type) {
            TourType::CLASSIC => $this->granted(OpsPermission::TOURS_VIEW),
            TourType::ORGANIZED => $this->granted(OpsPermission::ORGANIZED_TRIPS_VIEW),
            TourType::UNKNOWN => $this->granted(OpsPermission::TOURS_VIEW) && $this->granted(OpsPermission::ORGANIZED_TRIPS_VIEW),
        };
    }

    public function canManage(TourOperationalData $tour): bool
    {
        if (!$this->canView($tour)) return false;
        return match ($tour->type) {
            TourType::CLASSIC => $this->granted(OpsPermission::TOURS_MANAGE),
            TourType::ORGANIZED => $this->granted(OpsPermission::ORGANIZED_TRIPS_MANAGE),
            TourType::UNKNOWN => false,
        };
    }

    public function requireView(TourOperationalData $tour): void
    {
        if (!$this->canView($tour)) throw new AccessDeniedException('Access denied.');
    }

    public function requireManage(TourOperationalData $tour): void
    {
        if (!$this->canManage($tour)) throw new AccessDeniedException('Access denied.');
    }

    private function granted(OpsPermission $permission): bool
    {
        return $this->authorization->isGranted($permission->attribute());
    }
}
