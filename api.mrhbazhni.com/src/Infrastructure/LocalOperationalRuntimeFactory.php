<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Infrastructure;
use Doctrine\DBAL\Connection;
use Mrhbazhni\ToursApi\Application\{DisabledExecutionWorker, RecoverableExecutionWorker};
use Mrhbazhni\ToursApi\Domain\{AuthoritativeTourRepository, ProvisioningWorker};

/** Registered only in test. No credential or synthetic success implementation is part of production DI. */
final class LocalOperationalRuntimeFactory
{
    public static function source(?string $mode, #[\SensitiveParameter] ?string $dsn, AuthoritativeTourRepository $fallback,?WpTourFactsRepository $facts=null): AuthoritativeTourRepository
    {
        if (!in_array($mode,['legacy_readonly','wp_facts'],true)) return $fallback;
        if($mode==='wp_facts' && $facts===null)throw new \LogicException('Facts repository required.');
        return new LegacyOperationalTourRepository((new ConnectionFactory())->create($dsn ?? ''),$mode==='wp_facts'?$facts:null);
    }
    public static function worker(?string $mode, Connection $db, OperationRepository $operations, AuthoritativeTourRepository $tours, DisabledExecutionWorker $fallback): ProvisioningWorker
    {
        return in_array($mode,['legacy_readonly','wp_facts'],true) ? new RecoverableExecutionWorker(new OperationQueue($db), $operations, $tours, new DisabledProvisioningEngine()) : $fallback;
    }
}
