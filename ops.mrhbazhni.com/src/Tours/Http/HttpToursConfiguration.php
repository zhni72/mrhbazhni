<?php

declare(strict_types=1);

namespace App\Tours\Http;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class HttpToursConfiguration
{
    public bool $enabled;
    public string $baseUri;
    public float $timeout;
    public string $intentDirectory;

    public function __construct(
        string $environment, ?string $enabled, ?string $baseUri,
        #[\SensitiveParameter] private ?string $token,
        ?string $timeout = null, ?string $intentDirectory = null,
    ) {
        $parts = is_string($baseUri) ? parse_url($baseUri) : false;
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        $local = in_array($host, ['localhost','127.0.0.1','api-3a4-provider','api-3a4-disabled','api-3a4-loss'], true)
            || (is_string($host) && preg_match('/\A[a-z0-9-]+(?:\.[a-z0-9-]+)*\.test\z/D', $host));
        $seconds = $timeout === null ? 3.0 : (is_numeric($timeout) ? (float) $timeout : 0.0);
        $valid = $environment === 'test' && $enabled === '1' && is_array($parts) && $local
            && in_array($parts['scheme'] ?? '', ['http','https'], true)
            && !isset($parts['user'], $parts['pass']) && !isset($parts['query']) && !isset($parts['fragment'])
            && !isset($parts['user']) && !isset($parts['pass'])
            && in_array($parts['path'] ?? '', ['', '/'], true)
            && (!isset($parts['port']) || ($parts['port'] >= 1 && $parts['port'] <= 65535))
            && $baseUri === trim($baseUri) && !preg_match('/[\x00-\x20\x7F]/', $baseUri)
            && is_string($token) && preg_match('/\A[A-Za-z0-9._~+\/-]{32,512}={0,2}\z/D', $token)
            && $seconds >= 0.1 && $seconds <= 10;
        $this->enabled = (bool) $valid;
        $this->baseUri = $valid ? rtrim($baseUri, '/') : '';
        $this->timeout = $valid ? $seconds : 3.0;
        $this->intentDirectory = $intentDirectory ?? '';
    }

    public function credential(): string { return $this->enabled ? $this->token : ''; }
    public function __debugInfo(): array { return ['enabled' => $this->enabled]; }
}
