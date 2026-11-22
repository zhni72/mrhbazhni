<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

final class ConcurrencyTest extends DatabaseTestCase
{
    public static function races(): iterable
    {
        for ($i = 1; $i <= 5; ++$i) { yield 'same-'.$i => [false]; yield 'different-'.$i => [true]; }
    }

    #[DataProvider('races')]
    public function testConcurrentHttpPutIsSettledByTheDatabasePrimaryKey(bool $different): void
    {
        $barrier = sys_get_temp_dir().'/api-3a3-race-'.bin2hex(random_bytes(8));
        mkdir($barrier); $processes = []; $allPipes = [];
        $this->db->executeStatement('CREATE TRIGGER qa_race_delay BEFORE INSERT ON provisioning_operations FOR EACH ROW DO SLEEP(0.15)');
        try {
            foreach (['a' => 'rev_17', 'b' => $different ? 'rev_18' : 'rev_17'] as $child => $revision) {
                $process = proc_open([PHP_BINARY, __DIR__.'/race-worker.php', $barrier, $child, $revision],
                    [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
                self::assertIsResource($process); fclose($pipes[0]); $processes[$child] = $process; $allPipes[$child] = $pipes;
            }
            $deadline = microtime(true) + 30;
            while (!is_file($barrier.'/a.ready') || !is_file($barrier.'/b.ready')) {
                if (microtime(true) > $deadline) self::fail('Workers did not reach the common barrier.');
                usleep(1000);
            }
            touch($barrier.'/go'); $results = [];
            foreach ($processes as $child => $process) {
                $output = stream_get_contents($allPipes[$child][1]); $stderr = stream_get_contents($allPipes[$child][2]);
                fclose($allPipes[$child][1]); fclose($allPipes[$child][2]);
                self::assertSame(0, proc_close($process), $stderr); unset($processes[$child]);
                $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            }
            $statuses = array_column($results, 'status'); sort($statuses);
            self::assertSame($different ? [201,409] : [200,201], $statuses);
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM provisioning_operations'));
            $row = $this->db->fetchAssociative('SELECT * FROM provisioning_operations');
            self::assertSame('PENDING', $row['state']); self::assertSame(Fixture::ID, $row['operation_id']);
            foreach ($results as $result) {
                if ($result['status'] === 409) self::assertSame(['error' => ['code' => 'OPERATION_ID_CONFLICT']], $result['body']);
                else {
                    self::assertSame(Fixture::ID, $result['body']['operation_id']);
                    self::assertSame($row['expected_revision'], $result['body']['expected_revision']);
                }
            }
        } finally {
            foreach ($processes as $process) { proc_terminate($process); proc_close($process); }
            $this->db->executeStatement('DROP TRIGGER qa_race_delay');
            foreach (glob($barrier.'/*') as $file) unlink($file);
            rmdir($barrier);
        }
    }
}
