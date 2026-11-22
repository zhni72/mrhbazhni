<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Domain;

/** Immutable facts; sequence/time are delivery metadata, not a content revision. */
final readonly class WpTourFactsSnapshot
{
    private function __construct(public array $payload) {}
    public static function fromArray(mixed $data): self
    {
        $keys=['schema_version','tour_id','product_id','product_exists','wc_product_type','experience_type','currency','timezone','published','purchasable','in_stock','catalog_price','source_revision','source_sequence','exported_at'];
        if (!is_array($data) || array_is_list($data) || count($data)!==count($keys) || array_diff($keys,array_keys($data))!==[]) self::invalid();
        if ($data['schema_version']!==1 || !is_string($data['tour_id']) || !is_string($data['product_id'])) self::invalid();
        Command::assertTourId($data['tour_id']); Command::assertTourId($data['product_id']);
        foreach(['product_exists','published','purchasable','in_stock'] as $key) if (!is_bool($data[$key])) self::invalid();
        foreach(['wc_product_type','experience_type'] as $key) if (!is_string($data[$key]) || !preg_match('/\A[a-z0-9_-]{0,40}\z/D',$data[$key])) self::invalid();
        if (!is_string($data['currency']) || !preg_match('/\A[A-Z]{3}\z/D',$data['currency']) || !is_string($data['timezone']) || !in_array($data['timezone'],\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),true)) self::invalid();
        if ($data['catalog_price']!==null && (!is_string($data['catalog_price']) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/D',$data['catalog_price']))) self::invalid();
        if (!$data['product_exists'] && ($data['wc_product_type']!=='' || $data['experience_type']!=='' || $data['published'] || $data['purchasable'] || $data['in_stock'] || $data['catalog_price']!==null)) self::invalid();
        if (!is_int($data['source_sequence']) || $data['source_sequence']<1 || $data['source_sequence']>2147483647) self::invalid();
        $time=$data['exported_at'];
        if (!is_string($time) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/D',$time)) self::invalid();
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z',$time,new \DateTimeZone('UTC'));
        if ($date===false || $date->format('Y-m-d\TH:i:s.u\Z')!==$time) self::invalid();
        $snapshot=new self($data);
        if (!is_string($data['source_revision']) || !hash_equals($snapshot->revision(),$data['source_revision'])) self::invalid();
        return $snapshot;
    }
    public function facts(): array
    {
        $facts=$this->payload; unset($facts['source_sequence'],$facts['source_revision'],$facts['exported_at']); ksort($facts,SORT_STRING); return $facts;
    }
    public function revision(): string { return 'wp1_'.hash('sha256',self::json($this->facts())); }
    public function fingerprint(): string { $data=$this->payload;ksort($data,SORT_STRING);return hash('sha256',self::json($data)); }
    public function jsonPayload(): string { $data=$this->payload;ksort($data,SORT_STRING);return self::json($data); }
    private static function json(array $data): string {return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
    private static function invalid(): never {throw new ApiProblem(ErrorCode::INVALID_REQUEST);}
}
