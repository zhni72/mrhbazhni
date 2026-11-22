<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Tests\Operational;
use Doctrine\DBAL\Connection;
use Mrhbazhni\ToursApi\Domain\{Command, ErrorCode, ExecutionOutcome, ProvisioningEngine};

/** QA ONLY: toy effect, not Classic/Organized provisioning. No production service definition. */
final class SyntheticDurableEngine implements ProvisioningEngine
{
    public function __construct(private Connection $db, private string $mode = 'success') {}
    public function lookup(Command $c): ExecutionOutcome
    {
        $row = $this->db->fetchAssociative('SELECT * FROM qa_engine_receipts WHERE operation_id = ?', [$c->operationId]);
        if ($row === false) return ExecutionOutcome::notExecuted();
        if ($row['fingerprint'] !== $c->fingerprint() || $row['tour_id'] !== $c->tourId || $row['expected_revision'] !== $c->expectedRevision) return ExecutionOutcome::unavailable();
        return match ($row['state']) {
            'SUCCEEDED' => ExecutionOutcome::succeeded($row['revision']),
            'REJECTED' => ExecutionOutcome::rejected(ErrorCode::from($row['result_code'])),
            'FAILED' => ExecutionOutcome::failed(),
            'RUNNING' => ExecutionOutcome::running($row['branch']),
            default => ExecutionOutcome::unavailable(),
        };
    }
    public function execute(Command $c, string $branch): ExecutionOutcome
    {
        if (getenv('APP_ENV') !== 'test' || !in_array($branch, ['CLASSIC','ORGANIZED'], true)) throw new \LogicException();
        $key = 'qaengine_'.substr(hash('sha256',$c->operationId),0,48);
        if ((int) $this->db->fetchOne('SELECT GET_LOCK(?, 5)', [$key]) !== 1) return ExecutionOutcome::unavailable();
        try {
            $old = $this->lookup($c);
            $storedBranch = $this->db->fetchOne('SELECT branch FROM qa_engine_receipts WHERE operation_id = ?', [$c->operationId]);
            if ($storedBranch !== false && $storedBranch !== $branch) return ExecutionOutcome::unavailable();
            if (!in_array($old->state, ['NOT_EXECUTED','RUNNING'], true)) return $old;
            if ($old->state === 'RUNNING' && $old->branch !== $branch) return ExecutionOutcome::unavailable();
            if ($old->state === 'NOT_EXECUTED') {
                $this->db->beginTransaction();
                $this->db->insert('qa_engine_receipts', ['operation_id'=>$c->operationId,'fingerprint'=>$c->fingerprint(),'tour_id'=>$c->tourId,'expected_revision'=>$c->expectedRevision,'branch'=>$branch,'state'=>'RUNNING']);
                $this->db->commit();
            }
            if ($this->mode === 'after_admission') return ExecutionOutcome::unavailable();
            $this->db->beginTransaction();
            $this->db->fetchOne('SELECT operation_id FROM qa_engine_receipts WHERE operation_id = ? FOR UPDATE', [$c->operationId]);
            $this->db->fetchOne('SELECT tour_id FROM tours WHERE tour_id = ? FOR UPDATE', [$c->tourId]);
            $tour = LocalFixture::source()->find($c->tourId);
            if ($tour === null || $tour['revision'] !== $c->expectedRevision || $tour['type'] !== $branch) {
                $this->terminal($c,'REJECTED',ErrorCode::REVISION_CONFLICT->value);
            } elseif ($this->mode === 'reject' || $this->mode === 'lost_rejection') {
                $this->terminal($c,'REJECTED',ErrorCode::PROVISIONING_REJECTED->value);
            } else {
                // Fenced toy effect + durable receipt in the SAME engine transaction.
                $this->db->insert('qa_engine_effects',['operation_id'=>$c->operationId,'branch'=>$branch]);
                $this->db->executeStatement('UPDATE tours SET max_capacity = max_capacity + 1 WHERE tour_id = ?',[$c->tourId]);
                if ($this->mode === 'exception') throw new \RuntimeException('Synthetic rollback');
                // Reuse the source fingerprint on this transaction's own writes, test-only.
                $source = new \Mrhbazhni\ToursApi\Infrastructure\LegacyOperationalTourRepository($this->db);
                $snapshot = (new \ReflectionMethod($source, 'read'))->invoke($source, $c->tourId);
                $this->terminal($c,'SUCCEEDED',null,$snapshot['revision']);
            }
            $this->db->commit();
            if (in_array($this->mode,['lost_success','lost_rejection'],true)) throw new \RuntimeException('Simulated lost acknowledgement AFTER commit');
            return $this->lookup($c);
        } catch (\Throwable $e) {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
                // Failure is recorded only after proven rollback of the toy business effect.
                $this->db->beginTransaction();
                $this->terminal($c,'FAILED',ErrorCode::PROVISIONING_FAILED->value);
                $this->db->commit();
                return $this->lookup($c);
            }
            throw $e;
        } finally { $this->db->fetchOne('SELECT RELEASE_LOCK(?)',[$key]); }
    }
    private function terminal(Command $c,string $state,?string $code,?string $revision=null): void
    {
        $this->db->executeStatement('UPDATE qa_engine_receipts SET state=?,result_code=?,revision=? WHERE operation_id=?',[$state,$code,$revision,$c->operationId]);
    }
}
