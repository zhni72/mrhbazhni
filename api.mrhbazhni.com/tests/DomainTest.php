<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Tests;

use Mrhbazhni\ToursApi\Domain\{ApiProblem, Command, OperationState, TransitionPolicy};
use Mrhbazhni\ToursApi\Security\ServiceAuthenticator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DomainTest extends TestCase
{
    public function testCanonicalCommandFingerprintIsStableAndRejectsExtraInputs(): void
    {
        $a = Command::parse(Fixture::ID, ['tour_id' => '9', 'expected_revision' => 'rev_17']);
        $b = Command::parse(Fixture::ID, ['expected_revision' => 'rev_17', 'tour_id' => '9']);
        self::assertSame($a->fingerprint(), $b->fingerprint());
        self::assertSame(hash('sha256', '{"tour_id":"9","expected_revision":"rev_17"}'), $a->fingerprint());
        self::assertNotSame($a->fingerprint(), (new Command(Fixture::ID, '9', 'rev_18'))->fingerprint());
        $this->expectException(ApiProblem::class);
        Command::parse(Fixture::ID, ['tour_id' => '9', 'expected_revision' => 'rev_17', 'type' => 'CLASSIC']);
    }

    public static function invalidCommands(): iterable
    {
        foreach (['', 'invalid', strtoupper(Fixture::ID), Fixture::ID.'x', str_replace('-42d3-', '-12d3-', Fixture::ID)] as $id) yield [$id, ['tour_id' => '9', 'expected_revision' => 'rev_17']];
        yield [Fixture::ID, null]; yield [Fixture::ID, []]; yield [Fixture::ID, ['tour_id' => 9, 'expected_revision' => 'x']];
        yield [Fixture::ID, ['tour_id' => '09', 'expected_revision' => 'x']];
        yield [Fixture::ID, ['tour_id' => '9', 'expected_revision' => '']];
        yield [Fixture::ID, ['tour_id' => '9', 'expected_revision' => ['x']]];
    }

    #[DataProvider('invalidCommands')]
    public function testInvalidCommandsFailClosed(string $id, mixed $body): void
    {
        $this->expectException(ApiProblem::class); Command::parse($id, $body);
    }

    public static function transitions(): iterable
    {
        foreach (OperationState::cases() as $from) foreach (OperationState::cases() as $to) yield $from->value.'-'.$to->value => [$from, $to];
    }

    #[DataProvider('transitions')]
    public function testCompleteStateMatrix(OperationState $from, OperationState $to): void
    {
        $expected = ($from === OperationState::PENDING && $to === OperationState::RUNNING)
            || ($from === OperationState::RUNNING && in_array($to, [OperationState::SUCCEEDED, OperationState::REJECTED, OperationState::FAILED], true));
        self::assertSame($expected, (new TransitionPolicy())->allows($from, $to));
    }

    public function testBearerHashAndFineScopeAuthorization(): void
    {
        Fixture::configure();
        $auth = new ServiceAuthenticator($_SERVER['API_SERVICE_CREDENTIALS']);
        $all = $auth->authenticate('Bearer '.Fixture::TOKEN);
        self::assertSame('ops-qa', $all->identity);
        self::assertTrue($all->allows('provisioning:write'));
        self::assertTrue($all->allows('provisioning:read'));
        self::assertFalse($auth->authenticate('Bearer '.Fixture::READ_TOKEN)->allows('provisioning:write'));
        self::assertFalse($auth->authenticate('Bearer '.Fixture::WRITE_TOKEN)->allows('provisioning:read'));
        self::assertTrue($auth->authenticate('Bearer '.Fixture::LEGACY_TOKEN)->allows('provisioning:write'));
        self::assertTrue($auth->authenticate('Bearer '.Fixture::LEGACY_TOKEN)->allows('provisioning:read'));
        self::assertStringNotContainsString(Fixture::TOKEN, $_SERVER['API_SERVICE_CREDENTIALS']);
    }

    public static function invalidCredentials(): iterable
    {
        yield ['', 'Bearer '.Fixture::TOKEN]; yield ['[]', 'Bearer '.Fixture::TOKEN];
        yield ['bad json', 'Bearer '.Fixture::TOKEN]; yield ['{}', 'Bearer '.Fixture::TOKEN];
        yield ['[]', '']; yield ['[]', 'Basic xxx'];
        yield ['[{"service_id":"ops","token_sha256":"not-a-hash","scopes":[]}]', 'Bearer '.Fixture::TOKEN];
        foreach ([[[]], [42], [null], ['unknown:scope']] as $scopes) {
            yield [json_encode([['service_id' => 'ops', 'token_sha256' => hash('sha256', Fixture::TOKEN), 'scopes' => $scopes]], JSON_THROW_ON_ERROR), 'Bearer '.Fixture::TOKEN];
        }
    }

    #[DataProvider('invalidCredentials')]
    public function testMissingInvalidConfigurationAndBearerAreRejected(string $configuration, string $authorization): void
    {
        try { (new ServiceAuthenticator($configuration))->authenticate($authorization); self::fail(); }
        catch (ApiProblem $error) { self::assertSame('UNAUTHENTICATED', $error->reason->value); self::assertNull($error->getPrevious()); }
    }
}
