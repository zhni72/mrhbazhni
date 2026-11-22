<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Infrastructure;
use Doctrine\DBAL\Connection;
use Mrhbazhni\ToursApi\Domain\{ApiProblem,Clock,ErrorCode,WpFactsConflict,WpTourFactsSnapshot};

final class WpTourFactsRepository
{
    public function __construct(private Connection $db,private Clock $clock) {}
    public function accept(string $producer,WpTourFactsSnapshot $snapshot): array
    {
        $p=$snapshot->payload;$id=$p['tour_id'];$key='wpfacts_'.substr(hash('sha256',$id),0,48);$locked=false;
        try {
            if ($this->db->isTransactionActive()) throw new \LogicException();
            $locked=(int)$this->db->fetchOne('SELECT GET_LOCK(?,5)',[$key])===1;
            if (!$locked) throw new \RuntimeException();
            $this->db->beginTransaction();
            $head=$this->db->fetchAssociative('SELECT producer_id,source_sequence,source_revision FROM wp_tour_facts_heads WHERE tour_id=? FOR UPDATE',[$id]);
            if ($head!==false && $head['producer_id']!==$producer) throw new WpFactsConflict();
            $old=$this->db->fetchAssociative('SELECT payload_fingerprint FROM wp_tour_facts_deliveries WHERE tour_id=? AND source_sequence=?',[$id,$p['source_sequence']]);
            if ($old!==false) {
                if (!hash_equals($old['payload_fingerprint'],$snapshot->fingerprint())) throw new WpFactsConflict();
            } else {
                if ($head!==false && (int)$head['source_sequence'] >= $p['source_sequence']) throw new WpFactsConflict();
                $now=$this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
                $factsJson=json_encode($snapshot->facts(),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
                $existing=$this->db->fetchAssociative('SELECT payload_json FROM wp_tour_facts_projection WHERE tour_id=? AND source_revision=?',[$id,$p['source_revision']]);
                if($existing!==false && $existing['payload_json']!==$factsJson)throw new WpFactsConflict();
                $time=str_replace(['T','Z'],[' ',''],$p['exported_at']);
                if($existing===false)$this->db->insert('wp_tour_facts_projection',['tour_id'=>$id,'product_id'=>$p['product_id'],'source_revision'=>$p['source_revision'],'payload_fingerprint'=>hash('sha256',$factsJson),'payload_json'=>$factsJson,'producer_id'=>$producer,'exported_at'=>$time,'received_at'=>$now]);
                $this->db->insert('wp_tour_facts_deliveries',['tour_id'=>$id,'source_sequence'=>$p['source_sequence'],'source_revision'=>$p['source_revision'],'payload_fingerprint'=>$snapshot->fingerprint(),'payload_json'=>$snapshot->jsonPayload(),'exported_at'=>$time,'received_at'=>$now]);
                if ($head===false) $this->db->insert('wp_tour_facts_heads',['tour_id'=>$id,'source_sequence'=>$p['source_sequence'],'source_revision'=>$p['source_revision'],'producer_id'=>$producer]);
                else $this->db->executeStatement('UPDATE wp_tour_facts_heads SET source_sequence=?,source_revision=? WHERE tour_id=? AND producer_id=?',[$p['source_sequence'],$p['source_revision'],$id,$producer]);
            }
            $this->db->commit();
            return ['tour_id'=>$id,'source_revision'=>$p['source_revision'],'source_sequence'=>$p['source_sequence'],'accepted'=>true];
        } catch (WpFactsConflict $e) { $this->rollback();throw $e; }
        catch (\Throwable) { $this->rollback();throw new ApiProblem(ErrorCode::BACKEND_UNAVAILABLE); }
        finally {if($locked)try{$this->db->fetchOne('SELECT RELEASE_LOCK(?)',[$key]);}catch(\Throwable){$this->db->close();}}
    }
    public function find(string $tourId): ?WpTourFactsSnapshot
    {
        try {
            if($this->db->isTransactionActive())throw new \LogicException('Fresh facts read requires autocommit.');
            $row=$this->db->fetchAssociative('SELECT d.payload_json,d.source_revision,d.payload_fingerprint,p.payload_json AS facts_json,p.payload_fingerprint AS facts_fingerprint,h.source_revision AS head_revision FROM wp_tour_facts_heads h JOIN wp_tour_facts_deliveries d ON d.tour_id=h.tour_id AND d.source_sequence=h.source_sequence JOIN wp_tour_facts_projection p ON p.tour_id=d.tour_id AND p.source_revision=d.source_revision WHERE h.tour_id=?',[$tourId]);
            if ($row===false) return null;
            $snapshot=WpTourFactsSnapshot::fromArray(json_decode($row['payload_json'],true,flags:JSON_THROW_ON_ERROR));
            $factsJson=json_encode($snapshot->facts(),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            if ($snapshot->payload['tour_id']!==$tourId || $row['head_revision']!==$row['source_revision'] || $row['facts_json']!==$factsJson || !hash_equals(hash('sha256',$factsJson),$row['facts_fingerprint']) || !hash_equals($snapshot->revision(),$row['source_revision']) || !hash_equals($snapshot->fingerprint(),$row['payload_fingerprint'])) throw new \RuntimeException();
            return $snapshot;
        } catch (\Throwable) {throw new ApiProblem(ErrorCode::BACKEND_UNAVAILABLE);}
    }
    private function rollback(): void {try{if($this->db->isTransactionActive())$this->db->rollBack();}catch(\Throwable){$this->db->close();}}
}
