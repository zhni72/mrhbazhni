<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Tests;

use Mrhbazhni\ToursApi\Application\DisabledExecutionWorker;
use Mrhbazhni\ToursApi\Domain\{AuthoritativeTourRepository, Command};
use Mrhbazhni\ToursApi\Infrastructure\{DisabledClassicExecutor, DisabledOrganizedExecutor};
use PHPUnit\Framework\Attributes\DataProvider;

final class WorkerTest extends DatabaseTestCase
{
    public static function types(): iterable { yield ['CLASSIC']; yield ['ORGANIZED']; yield ['UNKNOWN']; }

    #[DataProvider('types')]
    public function testBothDisabledBranchesCannotSucceedAndUnknownCannotFallBack(string $type): void
    {
        $source = new class($type) implements AuthoritativeTourRepository {
            public function __construct(private string $type) {}
            public function page(?string $cursor, int $limit): array { return ['items' => [Fixture::tour($this->type)], 'next_cursor' => null]; }
            public function find(string $tourId): ?array { return Fixture::tour($this->type); }
        };
        $this->repository->admit('ops-qa', new Command(Fixture::ID, '9', 'rev_17'));
        self::assertTrue((new DisabledExecutionWorker($this->repository, $source, new DisabledClassicExecutor(), new DisabledOrganizedExecutor()))->runOne());
        $operation = $this->repository->findOwned(Fixture::ID, 'ops-qa');
        self::assertSame($type === 'UNKNOWN' ? 'REJECTED' : 'FAILED', $operation->state->value);
        self::assertSame($type === 'UNKNOWN' ? 'UNKNOWN_TOUR_TYPE' : 'PROVISIONING_FAILED', $operation->resultCode);
        self::assertNull($operation->authoritativeRevision);
        self::assertFalse((new DisabledExecutionWorker($this->repository, $source, new DisabledClassicExecutor(), new DisabledOrganizedExecutor()))->runOne());
    }
}
