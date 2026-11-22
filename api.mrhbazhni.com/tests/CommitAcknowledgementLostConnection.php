<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Tests;

use Doctrine\DBAL\Connection;

final class CommitAcknowledgementLostConnection extends Connection
{
    public function commit(): void
    {
        parent::commit();
        throw new \RuntimeException('QA lost acknowledgement after real COMMIT.');
    }
}
