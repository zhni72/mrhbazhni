<?php

declare(strict_types=1);

namespace App\Security\Rbac;

use App\Security\Audit\OpsAuditReason;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Internal policy signal, propagated only after a confirmed rollback. */
#[Exclude]
final class OpsRbacMutationDenied extends \RuntimeException
{
    public function __construct(public readonly OpsAuditReason $reason)
    {
        parent::__construct('RBAC operation refused.');
    }
}
