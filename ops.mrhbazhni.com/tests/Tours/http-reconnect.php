<?php

require dirname(__DIR__,2).'/vendor/autoload.php';

use App\Tests\Tours\HttpE2EEnvironment;
use App\Tours\ProvisioningObservation;

$context = HttpE2EEnvironment::context($argv[1],directory:HttpE2EEnvironment::required('MRHBA_API_INTENT_DIR'));
try {
    $context['app']->provision($argv[2]);
    echo '{"kind":"unexpected"}';
} catch (ProvisioningObservation $observation) {
    echo json_encode(['kind'=>$observation->kind,'operation_id'=>$observation->operationId,'state'=>$observation->providerState],JSON_THROW_ON_ERROR);
}
