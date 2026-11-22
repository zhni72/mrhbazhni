<?php

declare(strict_types=1);

namespace App\Tours\Http;

use App\Tours\Api\{ApiErrorCode, ApiResponse, ProvisioningCommand, ToursApiException, ToursApiTransport};
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[Exclude]
final class SymfonyToursApiTransport implements ToursApiTransport
{
    private HttpClientInterface $client;

    public function __construct(private readonly HttpToursConfiguration $configuration, ?HttpClientInterface $client = null)
    {
        // Deliberately no framework profiler, logger, RetryableHttpClient or redirect follower.
        $this->client = $client ?? HttpClient::create();
    }

    public function request(string $method, string $path, ?array $body = null): ApiResponse
    {
        if (!$this->configuration->enabled) throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
        $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
        $operation = preg_match('~\A/v1/provisioning-operations/('.$uuid.')\z~D', $path, $match);
        $read = $method === 'GET' && $body === null && ($operation
            || preg_match('~\A/v1/tours(?:/[1-9][0-9]{0,19}|(?:\?limit=(?:[1-9][0-9]?|100)(?:&cursor=[A-Za-z0-9_-]{1,512})?)?)\z~D', $path));
        $write = $method === 'PUT' && $operation && is_array($body) && count($body) === 2
            && isset($body['tour_id'], $body['expected_revision'])
            && is_string($body['tour_id']) && is_string($body['expected_revision']);
        if (!$read && !$write) throw new ToursApiException(ApiErrorCode::INVALID_REQUEST);
        if ($write) new ProvisioningCommand($match[1], $body['tour_id'], $body['expected_revision']);
        try {
            $options = ['headers' => ['Authorization' => 'Bearer '.$this->configuration->credential(), 'Accept' => 'application/json'],
                'timeout' => $this->configuration->timeout, 'max_duration' => $this->configuration->timeout,
                'max_redirects' => 0, 'verify_peer' => true, 'verify_host' => true, 'extra' => ['trace_content' => false]];
            if ($body !== null) $options['json'] = $body;
            $response = $this->client->request($method, $this->configuration->baseUri.$path, $options);
            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $contentType = $headers['content-type'][0] ?? '';
            if (strtolower(trim(explode(';', $contentType, 2)[0])) !== 'application/json') throw new ToursApiException(ApiErrorCode::INVALID_RESPONSE);
            $content = '';
            foreach ($this->client->stream($response, $this->configuration->timeout) as $chunk) {
                if ($chunk->isTimeout()) throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
                $content .= $chunk->getContent();
                if (strlen($content) > 4 * 1024 * 1024) { $response->cancel(); throw new ToursApiException(ApiErrorCode::INVALID_RESPONSE); }
            }
            $decoded = json_decode($content, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) throw new ToursApiException(ApiErrorCode::INVALID_RESPONSE);
            return new ApiResponse($status, $decoded, $contentType);
        } catch (ToursApiException $error) {
            throw new ToursApiException($error->reason);
        } catch (\JsonException) {
            throw new ToursApiException(ApiErrorCode::INVALID_RESPONSE);
        } catch (\Throwable) {
            throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
        }
    }
}
