<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Tests;

use Doctrine\DBAL\DriverManager;
use Mrhbazhni\ToursApi\Application\OperationService;
use Mrhbazhni\ToursApi\Domain\{ApiProblem, Command, ErrorCode, OperationState, SystemClock, TransitionPolicy};
use Mrhbazhni\ToursApi\Infrastructure\OperationRepository;

final class RepositoryTest extends DatabaseTestCase
{
    public function testDurableAdmissionRetryAndImmutableCommand(): void
    {
        $command = new Command(Fixture::ID, '9', 'rev_17');
        $first = $this->repository->admit('ops-qa', $command);
        self::assertTrue($first->created);
        self::assertSame(OperationState::PENDING, $first->operation->state);
        $fresh = new OperationRepository(Fixture::connection(), new SystemClock(), new TransitionPolicy());
        self::assertSame($first->operation->wire(), $fresh->findOwned(Fixture::ID, 'ops-qa')->wire());
        $retry = $fresh->admit('ops-qa', $command);
        self::assertFalse($retry->created); self::assertSame($first->operation->wire(), $retry->operation->wire());
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM provisioning_operations'));
        try { $fresh->admit('ops-qa', new Command(Fixture::ID, '10', 'rev_18')); self::fail(); }
        catch (ApiProblem $error) { self::assertSame(ErrorCode::OPERATION_ID_CONFLICT, $error->reason); }
        self::assertSame('9', $fresh->findOwned(Fixture::ID, 'ops-qa')->tourId);
    }

    public function testOwnerBindingSurvivesCredentialRotationAndHidesOtherOwners(): void
    {
        $command = new Command(Fixture::ID, '9', 'rev_17');
        $this->repository->admit('ops-qa', $command);
        self::assertNull($this->repository->findOwned(Fixture::ID, 'other-qa'));
        try { $this->repository->admit('other-qa', $command); self::fail(); }
        catch (ApiProblem $error) { self::assertSame(ErrorCode::OPERATION_NOT_FOUND, $error->reason); }
        self::assertFalse($this->repository->admit('ops-qa', $command)->created);
    }

    public function testTransitionsAreLockedAndTerminalCannotBeReexecuted(): void
    {
        $command = new Command(Fixture::ID, '9', 'rev_17');
        $this->repository->admit('ops-qa', $command);
        try { $this->repository->transition(Fixture::ID, 'ops-qa', OperationState::PENDING, OperationState::FAILED, ErrorCode::PROVISIONING_FAILED); self::fail(); }
        catch (\DomainException) { self::assertSame(OperationState::PENDING, $this->repository->findOwned(Fixture::ID, 'ops-qa')->state); }
        self::assertNotNull($this->repository->claimNext());
        self::assertNull($this->repository->claimNext());
        self::assertTrue($this->repository->transition(Fixture::ID, 'ops-qa', OperationState::RUNNING, OperationState::FAILED, ErrorCode::PROVISIONING_FAILED));
        $terminal = $this->repository->findOwned(Fixture::ID, 'ops-qa');
        self::assertFalse($this->repository->transition(Fixture::ID, 'ops-qa', OperationState::RUNNING, OperationState::FAILED, ErrorCode::PROVISIONING_FAILED));
        self::assertNull($this->repository->claimNext());
        self::assertSame($terminal->wire(), $this->repository->findOwned(Fixture::ID, 'ops-qa')->wire());
        try { (new OperationService($this->repository))->put('ops-qa', $command); self::fail(); }
        catch (ApiProblem $error) { self::assertSame(ErrorCode::PROVISIONING_FAILED, $error->reason); self::assertSame($terminal->wire(), $error->operation->wire()); }
    }

    public function testLostCommitAcknowledgementIsRecoverableWithoutInventingFailed(): void
    {
        $params = $this->db->getParams(); $params['wrapperClass'] = CommitAcknowledgementLostConnection::class;
        $ambiguous = DriverManager::getConnection($params);
        $repository = new OperationRepository($ambiguous, new SystemClock(), new TransitionPolicy());
        try { $repository->admit('ops-qa', new Command(Fixture::ID, '9', 'rev_17')); self::fail(); }
        catch (ApiProblem $error) { self::assertSame(ErrorCode::BACKEND_UNAVAILABLE, $error->reason); }
        $durable = (new OperationService($this->repository))->get('ops-qa', Fixture::ID);
        self::assertSame(OperationState::PENDING, $durable->state);
        self::assertFalse($this->repository->admit('ops-qa', new Command(Fixture::ID, '9', 'rev_17'))->created);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM provisioning_operations'));
        $ambiguous->close();
    }

    public function testPrimaryKeyAndCheckConstraintsAreReal(): void
    {
        $this->repository->admit('ops-qa', new Command(Fixture::ID, '9', 'rev_17'));
        self::assertSame(['operation_id'], $this->db->createSchemaManager()->listTableIndexes('provisioning_operations')['primary']->getColumns());
        try { $this->db->executeStatement("UPDATE provisioning_operations SET state='IMPOSSIBLE' WHERE operation_id = ?", [Fixture::ID]); self::fail(); }
        catch (\Doctrine\DBAL\Exception) { self::assertSame('PENDING', $this->db->fetchOne('SELECT state FROM provisioning_operations')); }
    }
}
