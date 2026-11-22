<?php
/** Only the optional receipt path uses this object. No pricing/validation rules live here. */
class CityToursOrganizedProvisioningReceiptContext {
    private $repository;private $command;private $current_revision;private $result_revision;
    public function __construct(CityToursOrganizedProvisioningReceiptRepository $repository,array $command,callable $current_revision,callable $result_revision){$this->repository=$repository;$this->command=CityToursOrganizedProvisioningReceiptRepository::command($command);$this->current_revision=$current_revision;$this->result_revision=$result_revision;}
    public function matches_connection(mysqli $db): bool{return $this->repository->connection()===$db && $this->repository->owns_lock($this->command) && $this->repository->transactional_tables();}
    public function revision_is_current(): bool{return ($this->current_revision)($this->command)===$this->command['expected_revision'];}
    public function record_success(array $result): array {
        $revision=($this->result_revision)($result);
        if(!is_string($revision))throw new RuntimeException('result_revision_missing');
        $result['authoritative_revision']=$revision;
        $this->repository->succeed_inside_transaction($this->command,$result,$revision);return $result;
    }
}
