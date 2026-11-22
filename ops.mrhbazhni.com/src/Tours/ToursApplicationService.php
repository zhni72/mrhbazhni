<?php

declare(strict_types=1);

namespace App\Tours;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ToursApplicationService
{
    public function __construct(
        private readonly TourCatalog $catalog,
        private readonly TourAccess $access,
        private readonly TourProvisioningFacade $provisioning,
    ) {}

    public function listing(): array
    {
        $this->access->requireListing();
        $rows = [];
        foreach ($this->catalog->all() as $tour) {
            if ($this->access->canView($tour)) $rows[] = $this->view($tour);
        }
        return ['rows' => $rows, 'source_available' => $this->catalog->isAvailable()];
    }

    public function detail(string $tourId): array
    {
        $tour = $this->find($tourId);
        $this->access->requireView($tour);
        return $this->view($tour);
    }

    public function provision(string $tourId): ProvisioningResult
    {
        $tour = $this->find($tourId);
        $this->access->requireManage($tour);
        return $this->provisioning->provision($tour);
    }

    private function find(string $tourId): TourOperationalData
    {
        $this->access->requireListing();
        $tour = $this->catalog->find($tourId) ?? throw new NotFoundHttpException('Tour unavailable.');
        if ($tour->id !== $tourId) throw new \UnexpectedValueException('Operational tour identity mismatch.');
        return $tour;
    }

    private function view(TourOperationalData $tour): array
    {
        return [
            'tour' => $tour,
            'provisioning_state' => $this->provisioning->stateFor($tour),
            'can_provision' => $this->access->canManage($tour) && $this->provisioning->canProvision($tour),
        ];
    }
}
