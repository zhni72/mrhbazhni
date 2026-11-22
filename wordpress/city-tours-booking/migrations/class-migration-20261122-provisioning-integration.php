<?php
/** Additive integration schema. Explicit invocation only; no bootstrap side effects. */
class CityToursMigration20261122ProvisioningIntegration {
    public static function statements(): array {
        return [
            "CREATE TABLE IF NOT EXISTS organized_provisioning_receipts (operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY, tour_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, expected_revision VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, command_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, result_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL, result_json TEXT DEFAULT NULL, authoritative_revision VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL, created_at DATETIME(6) NOT NULL, completed_at DATETIME(6) DEFAULT NULL, CHECK(state IN ('RUNNING','SUCCEEDED','REJECTED','FAILED')), CHECK((state='RUNNING' AND completed_at IS NULL AND result_code IS NULL) OR (state IN ('SUCCEEDED','REJECTED','FAILED') AND completed_at IS NOT NULL AND result_code IS NOT NULL)), CHECK(state<>'SUCCEEDED' OR (result_json IS NOT NULL AND authoritative_revision IS NOT NULL))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS wp_tour_facts_export_state (tour_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, source_sequence BIGINT UNSIGNED NOT NULL, payload_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, payload_json TEXT NOT NULL, pending TINYINT NOT NULL, CHECK(source_sequence BETWEEN 1 AND 2147483647), CHECK(pending IN (0,1))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }
    public static function up(mysqli $db): array {
        try {
            foreach(self::statements() as $sql) if(!$db->query($sql)) return ['success'=>false,'code'=>'integration_schema_failed'];
            foreach(['organized_provisioning_receipts','wp_tour_facts_export_state'] as $table) {
                $s=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$s->bind_param('s',$table);$s->execute();
                if(strtoupper((string)($s->get_result()->fetch_row()[0]??''))!=='INNODB')return ['success'=>false,'code'=>'integration_engine_invalid'];
                $s=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX");$s->bind_param('s',$table);$s->execute();$primary=array_column($s->get_result()->fetch_all(MYSQLI_ASSOC),'COLUMN_NAME');
                if($primary!==[$table==='organized_provisioning_receipts'?'operation_id':'tour_id'])return ['success'=>false,'code'=>'integration_primary_key_invalid'];
            }
            $db->query('SELECT operation_id,tour_id,expected_revision,command_fingerprint,state,result_code,result_json,authoritative_revision,created_at,completed_at FROM organized_provisioning_receipts LIMIT 0');
            $db->query('SELECT tour_id,source_sequence,payload_fingerprint,payload_json,pending FROM wp_tour_facts_export_state LIMIT 0');
            return ['success'=>true,'code'=>'integration_schema_ready'];
        }catch(Throwable $e){return ['success'=>false,'code'=>'integration_schema_failed'];}
    }
}
