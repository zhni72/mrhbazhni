<?php

declare(strict_types=1);

namespace App\Tests\Tours;

use App\Tours\Api\{ApiErrorCode, ToursApiClient, ToursApiException};
use App\Tours\Http\{HttpToursConfiguration, SymfonyToursApiTransport};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
use Symfony\Component\HttpClient\Exception\TransportException;

final class ToursHttpTransportTest extends TestCase
{
    private function token(): string
    {
        $token = getenv('MRHBA_API_TOKEN');
        if (!is_string($token) || $token === '') throw new \RuntimeException('Ephemeral QA credential ENV required.');
        return $token;
    }

    public static function disabledConfigurations(): iterable
    {
        yield ['prod','1','http://api-3a4-provider:8080'];
        yield ['test',null,'http://api-3a4-provider:8080'];
        yield ['test','0','http://api-3a4-provider:8080'];
        yield ['test','1',null];
        yield ['test','1','https://api.mrhbazhni.com'];
        yield ['test','1','http://api-3a4-provider:8080/private'];
        yield ['test','1','http://api-3a4-provider:8080?credential=x'];
        yield ['test','1','http://user@api-3a4-provider:8080'];
    }

    #[DataProvider('disabledConfigurations')]
    public function testConfigurationCannotEnablePublicOrProductionIO(string $env, ?string $enabled, ?string $base): void
    {
        $config = new HttpToursConfiguration($env, $enabled, $base, $this->token());
        self::assertFalse($config->enabled);
        $calls = 0;
        $client = new MockHttpClient(function () use (&$calls): MockResponse { ++$calls; return new MockResponse('{}'); });
        try { (new SymfonyToursApiTransport($config, $client))->request('GET', '/v1/tours'); self::fail(); }
        catch (ToursApiException $error) { self::assertSame(ApiErrorCode::BACKEND_UNAVAILABLE, $error->reason); }
        self::assertSame(0, $calls);
    }

    public function testBearerComesFromEnvironmentAndRedirectRetryAreDisabled(): void
    {
        $token = $this->token(); $calls = 0;
        $client = new MockHttpClient(function ($method, $url, $options) use ($token, &$calls): MockResponse {
            ++$calls; self::assertSame('GET', $method); self::assertSame('http://api-3a4-provider:8080/v1/tours?limit=50', $url);
            $headers = implode("\n", $options['headers']);
            self::assertTrue(str_contains($headers, 'Bearer '.$token), 'Bearer authentication must be present.');
            self::assertSame(0, $options['max_redirects']); self::assertTrue($options['verify_peer']); self::assertTrue($options['verify_host']);
            return new MockResponse('{"items":[],"next_cursor":null}', ['http_code' => 200, 'response_headers' => ['content-type: application/json']]);
        });
        $config = new HttpToursConfiguration('test', '1', 'http://api-3a4-provider:8080', $token);
        self::assertSame([], (new ToursApiClient(new SymfonyToursApiTransport($config, $client)))->catalog()->items);
        self::assertSame(1, $calls);
        self::assertFalse(str_contains(print_r($config, true), $token), 'Configuration debug output must redact credentials.');
    }

    public function testAbsentCredentialNeverPerformsHTTP(): void
    {
        $calls = 0;
        $client = new MockHttpClient(function () use (&$calls): MockResponse {++$calls;return new MockResponse('{}');});
        foreach ([null,''] as $token) {
            $configuration = new HttpToursConfiguration('test','1','http://api-3a4-provider:8080',$token);
            self::assertFalse($configuration->enabled);
            try {(new SymfonyToursApiTransport($configuration,$client))->request('GET','/v1/tours');self::fail();}
            catch (ToursApiException $error) {self::assertSame(ApiErrorCode::BACKEND_UNAVAILABLE,$error->reason);}
        }
        self::assertSame(0,$calls);
    }

    public function testTransportExceptionIsReplacedWithoutCauseOrCredential(): void
    {
        $token = $this->token(); $calls = 0;
        $client = new MockHttpClient(function () use ($token, &$calls): never { ++$calls; throw new TransportException('internal-host '.$token); });
        try {
            (new SymfonyToursApiTransport(new HttpToursConfiguration('test','1','http://api-3a4-provider:8080',$token), $client))->request('GET','/v1/tours');
            self::fail();
        } catch (ToursApiException $error) {
            self::assertNull($error->getPrevious());
            self::assertFalse(str_contains($error->getMessage(), $token));
            self::assertFalse(str_contains($error->getMessage(), 'internal-host'));
        }
        self::assertSame(1, $calls);
    }

    public static function invalidPaths(): iterable
    {
        yield ['POST','/v1/tours',null]; yield ['GET','//public.example/v1/tours',null];
        yield ['GET','/v1/tours/../private',null]; yield ['GET','/v1/tours?extra=x',null];
        yield ['PUT','/v1/provisioning-operations/bad',[]];
    }

    #[DataProvider('invalidPaths')]
    public function testOnlyFrozenRelativeResourcesCanBeRequested(string $method, string $path, ?array $body): void
    {
        $calls = 0;
        $client = new MockHttpClient(function () use (&$calls): MockResponse { ++$calls; return new MockResponse('{}'); });
        try { (new SymfonyToursApiTransport(new HttpToursConfiguration('test','1','http://api-3a4-provider:8080',$this->token()),$client))->request($method,$path,$body); self::fail(); }
        catch (ToursApiException $error) { self::assertSame(ApiErrorCode::INVALID_REQUEST,$error->reason); }
        self::assertSame(0,$calls);
    }
}
