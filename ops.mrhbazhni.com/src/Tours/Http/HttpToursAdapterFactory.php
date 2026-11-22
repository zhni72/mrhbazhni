<?php

declare(strict_types=1);

namespace App\Tours\Http;

use App\Security\Identity\OpsUser;
use App\Tours\Api\ToursApiClient;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

#[Exclude]
final class HttpToursAdapterFactory
{
    private HttpToursConfiguration $configuration;
    private ?HttpProvisioningGateway $gateway = null;

    public function __construct(
        private TokenStorageInterface $tokens,
        string $environment, ?string $enabled, ?string $baseUri,
        #[\SensitiveParameter] ?string $token, ?string $timeout, ?string $intentDirectory,
    ) {
        $this->configuration = new HttpToursConfiguration($environment, $enabled, $baseUri, $token, $timeout, $intentDirectory);
    }

    private function client(): ToursApiClient { return new ToursApiClient(new SymfonyToursApiTransport($this->configuration)); }
    public function catalog(): HttpTourCatalog { return new HttpTourCatalog($this->configuration, $this->client()); }

    public function gateway(): HttpProvisioningGateway
    {
        return $this->gateway ??= new HttpProvisioningGateway($this->configuration, $this->client(),
            new FileProvisioningIntentJournal($this->configuration), function (): string {
                $user = $this->tokens->getToken()?->getUser();
                return $user instanceof OpsUser ? $user->id : '';
            });
    }

    public function classic(): HttpClassicTourBackend { return new HttpClassicTourBackend($this->gateway()); }
    public function organized(): HttpOrganizedTripBackend { return new HttpOrganizedTripBackend($this->gateway()); }
}
