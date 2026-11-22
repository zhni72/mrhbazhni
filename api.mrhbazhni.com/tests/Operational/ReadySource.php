<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Tests\Operational;
use Mrhbazhni\ToursApi\Domain\AuthoritativeTourRepository;

/** Test harness eligibility only. Production source never invents READY. */
final class ReadySource implements AuthoritativeTourRepository
{
    public function __construct(private AuthoritativeTourRepository $source) {}
    public function find(string $id): ?array { $row = $this->source->find($id); if ($row !== null) $row['provisioning_state'] = 'READY'; return $row; }
    public function page(?string $cursor, int $limit): array { return $this->source->page($cursor, $limit); }
}
