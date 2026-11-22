<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Security;

use Mrhbazhni\ToursApi\Domain\{ApiProblem, ErrorCode};

final class ServiceAuthenticator
{
    public function __construct(#[\SensitiveParameter] private readonly string $configuration) {}

    public function authenticate(#[\SensitiveParameter] string $authorization): ServicePrincipal
    {
        if (!preg_match('/\ABearer ([A-Za-z0-9._~+\/-]{32,512}={0,2})\z/D', $authorization, $matches)) throw new ApiProblem(ErrorCode::UNAUTHENTICATED);
        try { $entries = json_decode($this->configuration, true, 16, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { throw new ApiProblem(ErrorCode::UNAUTHENTICATED); }
        if (!is_array($entries) || !array_is_list($entries) || count($entries) < 1 || count($entries) > 16) throw new ApiProblem(ErrorCode::UNAUTHENTICATED);
        $digest = hash('sha256', $matches[1]);
        $principal = null; $seen = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || count($entry) !== 3
                || !isset($entry['service_id'], $entry['token_sha256'], $entry['scopes'])
                || !is_string($entry['service_id']) || !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/D', $entry['service_id'])
                || !is_string($entry['token_sha256']) || !preg_match('/\A[0-9a-f]{64}\z/D', $entry['token_sha256'])
                || isset($seen[$entry['token_sha256']]) || !is_array($entry['scopes']) || !array_is_list($entry['scopes'])
                || count(array_filter($entry['scopes'], 'is_string')) !== count($entry['scopes'])
                || array_diff($entry['scopes'], ['tours:read', 'provisioning:read', 'provisioning:write', 'tours:provision', 'wp-facts:write']) !== []) throw new ApiProblem(ErrorCode::UNAUTHENTICATED);
            $seen[$entry['token_sha256']] = true;
            if (hash_equals($entry['token_sha256'], $digest)) $principal = new ServicePrincipal($entry['service_id'], $entry['scopes']);
        }
        return $principal ?? throw new ApiProblem(ErrorCode::UNAUTHENTICATED);
    }
}
