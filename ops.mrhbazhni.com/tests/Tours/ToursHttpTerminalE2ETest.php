<?php

declare(strict_types=1);

namespace App\Tests\Tours;

use App\Tours\Api\{OperationState, ProvisioningCommand};
use PHPUnit\Framework\TestCase;

final class ToursHttpTerminalE2ETest extends TestCase
{
    public function testDisabledWorkerSettlementIsReadByOPSWithoutFalseSuccess(): void
    {
        $db = HttpE2EEnvironment::database();
        $rows = $db->fetchAllAssociative('SELECT * FROM provisioning_operations');
        self::assertGreaterThanOrEqual(4,count($rows));
        $context = HttpE2EEnvironment::context('terminal-reader');
        $before = count($rows);
        foreach ($rows as $row) {
            $command = new ProvisioningCommand($row['operation_id'],$row['tour_id'],$row['expected_revision']);
            $observed = $context['api']->recover($command);
            self::assertFalse($observed->outcomeUnknown,'Controlled recovery reason: '.($observed->error?->value ?? 'none'));
            self::assertSame(OperationState::FAILED,$observed->operation->state);
            self::assertSame('PROVISIONING_FAILED',$observed->operation->resultCode);
            $replay = $context['api']->submit($command);
            self::assertFalse($replay->outcomeUnknown);
            self::assertSame(OperationState::FAILED,$replay->operation->state);
        }
        self::assertSame($before,(int)$db->fetchOne('SELECT COUNT(*) FROM provisioning_operations'));
        self::assertSame(0,(int)$db->fetchOne("SELECT COUNT(*) FROM provisioning_operations WHERE state='SUCCEEDED'"));
        $db->close();
    }
}
