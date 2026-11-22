<?php

declare(strict_types=1);

use App\Kernel;
use App\Security\Audit\OpsSecurityAuditWriter;
use App\Security\Identity\{OpsBootstrapConsoleSecretRedactor, OpsEmailCanonicalizer, OpsIdentityBootstrapService, OpsUser};
use App\Security\Password\{LocalOpsPasswordBlocklist, OpsPasswordPolicy, OpsPasswordService};
use App\Tests\Fixtures\{RecoveryBatchFixture, RecoveryHttpFixture, RecoveryQaConnection};
use Doctrine\DBAL\{Connection, DriverManager};
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\{ConsoleErrorEvent, ConsoleTerminateEvent};
use Symfony\Component\Console\EventListener\ErrorListener;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\Validator\Validation;

require dirname(__DIR__).'/bootstrap.php';

final class BootstrapQa
{
    private const TABLES = ['ops_users', 'ops_mfa_totp', 'ops_mfa_totp_replays', 'ops_mfa_recovery_codes',
        'ops_mfa_recovery_batches', 'ops_mfa_recovery_active_batches', 'ops_mfa_totp_replacements'];
    private const VERSIONS = ['20261104000100', '20261105000100', '20261106000100', '20261106000200',
        '20261106000300', '20261108000100', '20261108000200', '20261109000100'];
    private const EMAIL = 'Bootstrap.QA@example.invalid';
    private const KEY = 'initial_ops_identity';
    private readonly string $host;
    private readonly string $baseUrl;
    private readonly string $rootPassword;
    private readonly Connection $admin;
    private readonly string $run;
    private array $owned = [];
    private int $checks = 0;

    public function __construct()
    {
        RecoveryBatchFixture::assertIsolated();
        $this->host = (string) getenv('OPS_DB_QA_HOST');
        $this->baseUrl = (string) getenv('OPS_DATABASE_URL');
        $this->rootPassword = (string) getenv('OPS_BOOTSTRAP_QA_ADMIN_PASSWORD');
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $this->rootPassword)) throw new LogicException('QA admin scope is invalid.');
        $this->admin = $this->db(null, true);
        $this->run = bin2hex(random_bytes(5));
    }

    private function db(?string $name, bool $admin = false, bool $faults = false): Connection
    {
        if ($name !== null && !preg_match('/\Amrhbazhni_c3_qa_[a-f0-9]{10}_[a-z_]+\z/D', $name)) {
            throw new LogicException('Unsafe bootstrap QA schema.');
        }
        $p = parse_url($this->baseUrl);
        parse_str($p['query'] ?? '', $q);
        return DriverManager::getConnection([
            'driver' => 'pdo_mysql', 'host' => $this->host, 'dbname' => $name,
            'user' => $admin ? 'root' : 'ops_runtime', 'password' => $admin ? $this->rootPassword : $p['pass'],
            'serverVersion' => $q['serverVersion'], 'charset' => 'utf8mb4',
        ] + ($faults ? ['wrapperClass' => RecoveryQaConnection::class] : []));
    }

    private function newSchema(string $case, bool $full = false): array
    {
        $name = 'mrhbazhni_c3_qa_'.$this->run.'_'.$case;
        $this->admin->executeStatement('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
        $this->owned[] = $name;
        $admin = $this->db($name, true);
        foreach ($full ? self::VERSIONS : [self::VERSIONS[0], self::VERSIONS[7]] as $v) {
            foreach (self::migration($admin, $v, 'up') as $sql) $admin->executeStatement($sql);
        }
        foreach (self::migration($admin, '20261120000100', 'up') as $sql) $admin->executeStatement($sql);
        $admin->executeStatement("GRANT INSERT ON $name.ops_security_audit_events TO 'ops_runtime'@'%'");
        foreach ($full ? self::TABLES : ['ops_users'] as $table) {
            $admin->executeStatement("GRANT SELECT, INSERT, UPDATE, DELETE ON $name.$table TO 'ops_runtime'@'%'");
        }
        $admin->executeStatement("GRANT SELECT, UPDATE ON $name.ops_identity_bootstrap TO 'ops_runtime'@'%'");
        return [$name, $admin, $this->db($name, faults: true)];
    }

    private static function migration(Connection $db, string $version, string $direction): array
    {
        require_once dirname(__DIR__, 2).'/migrations/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        $migration = new $class($db, new NullLogger());
        $migration->$direction(new Schema());
        return array_map(static fn ($query) => $query->getStatement(), $migration->getSql());
    }

    private static function clock(): MockClock { return new MockClock(RecoveryHttpFixture::NOW); }

    private static function service(Connection $db): OpsIdentityBootstrapService
    {
        return new OpsIdentityBootstrapService($db, new OpsEmailCanonicalizer(Validation::createValidator()),
            new OpsPasswordService(new PasswordHasherFactory([OpsUser::class => ['algorithm' => 'bcrypt', 'cost' => 4]]),
                new OpsPasswordPolicy(new LocalOpsPasswordBlocklist())), self::clock(),
            new OpsSecurityAuditWriter($db, self::clock()));
    }

    private static function password(): string { return ' QA bootstrap '.bin2hex(random_bytes(12)).' '; }

    private function ok(bool $ok, string $label): void
    {
        ++$this->checks;
        if (!$ok) throw new LogicException($label);
    }

    private function refused(callable $run): void
    {
        try {
            $run();
        } catch (RuntimeException $e) {
            $this->ok($e->getMessage() === 'Initial OPS identity bootstrap unavailable.' && $e->getPrevious() === null,
                'Refusal does not expose internals.');
            return;
        }
        throw new LogicException('Expected bootstrap refusal.');
    }

    private function state(Connection $db, int $users, bool $consumed): void
    {
        $this->ok((int) $db->fetchOne('SELECT COUNT(*) FROM ops_users') === $users, 'Unexpected user count.');
        $r = $db->fetchAssociative('SELECT * FROM ops_identity_bootstrap');
        $this->ok($r !== false && $r['bootstrap_key'] === self::KEY, 'Singleton missing.');
        $this->ok($consumed === ($r['consumed_user_id'] !== null) && $consumed === ($r['consumed_at'] !== null), 'Unexpected singleton state.');
        $this->ok((int) $db->fetchOne('SELECT COUNT(*) FROM ops_security_audit_events') === ($consumed ? 1 : 0),
            'Identity mutation and durable event diverged.');
        if ($consumed && $users === 1) {
            $this->ok((string) $r['consumed_user_id'] === (string) $db->fetchOne('SELECT id FROM ops_users'), 'Wrong consumed user.');
        }
    }

    public function worker(string $name): void
    {
        $db = $this->db($name);
        $db->fetchOne('SELECT 1');
        echo "READY\n"; fflush(STDOUT);
        if (trim((string) fgets(STDIN)) !== 'GO') throw new LogicException('Missing worker signal.');
        try {
            self::service($db)->bootstrap(self::EMAIL, 'Concurrent QA', self::password());
            echo "SUCCESS\n";
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'Initial OPS identity bootstrap unavailable.') throw $e;
            echo "REFUSAL\n";
        }
    }

    private function concurrency(): void
    {
        [$name, $admin] = $this->newSchema('concurrency');
        $workers = [];
        try {
            $admin->beginTransaction();
            $admin->fetchOne('SELECT bootstrap_key FROM ops_identity_bootstrap FOR UPDATE');
            for ($i = 0; $i < 2; ++$i) {
                $p = proc_open([PHP_BINARY, __FILE__, '--worker', $name], [['pipe','r'], ['pipe','w'], ['pipe','w']], $pipes);
                if (!is_resource($p)) throw new LogicException('Worker launch failed.');
                $workers[] = [$p, $pipes];
                stream_set_timeout($pipes[1], 15);
            }
            foreach ($workers as [, $pipes]) $this->ok(fgets($pipes[1]) === "READY\n", 'Worker not ready.');
            foreach ($workers as [, $pipes]) { fwrite($pipes[0], "GO\n"); fflush($pipes[0]); }
            $count = 0;
            for ($i = 0; $i < 150; ++$i) {
                $count = (int) $this->admin->fetchOne(
                    "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = ? AND INFO LIKE 'SELECT bootstrap_key,%FOR UPDATE'",
                    [$name],
                );
                if ($count === 2) break;
                usleep(50000);
            }
            $this->ok($count === 2, 'Both workers must wait on the locked singleton.');
            $admin->commit();
            $results = [];
            foreach ($workers as [$p, $pipes]) {
                $results[] = trim((string) fgets($pipes[1]));
                foreach ($pipes as $pipe) fclose($pipe);
                $this->ok(proc_close($p) === 0, 'Worker did not exit cleanly.');
            }
            sort($results);
            $this->ok($results === ['REFUSAL', 'SUCCESS'], 'Concurrency allowed an invalid outcome.');
            $this->state($admin, 1, true);
            echo "CONCURRENT_BOOTSTRAP=1_SUCCESS_1_REFUSAL\n";
        } finally {
            if ($admin->isTransactionActive()) $admin->rollBack();
            foreach ($workers as [$p, $pipes]) if (is_resource($p)) {
                proc_terminate($p);
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                proc_close($p);
            }
        }
    }

    private function cli(string $name, array $command, array $answers = []): array
    {
        $url = str_replace('/mrhbazhni_ops_c4b_test?', '/'.$name.'?', $this->baseUrl);
        if ($url === $this->baseUrl) throw new LogicException('Could not isolate CLI URL.');
        $old = getenv('OPS_DATABASE_URL');
        putenv('OPS_DATABASE_URL='.$url);
        try { $p = proc_open($command, [['pipe','r'], ['pipe','w'], ['redirect',1]], $pipes); }
        finally { putenv('OPS_DATABASE_URL='.$old); }
        if (!is_resource($p)) throw new LogicException('CLI launch failed.');
        $output = '';
        try {
            stream_set_timeout($pipes[1], 20);
            foreach ($answers as $prompt => $answer) {
                while (!str_contains($output, $prompt)) {
                    $ch = fread($pipes[1], 1);
                    if ($ch === false || $ch === '') throw new LogicException('CLI prompt not reached.');
                    $output .= $ch;
                }
                fwrite($pipes[0], $answer."\n"); fflush($pipes[0]);
            }
            fclose($pipes[0]);
            $rest = stream_get_contents($pipes[1]);
            if ($rest === false || stream_get_meta_data($pipes[1])['timed_out']) throw new LogicException('CLI output timed out.');
            $output .= $rest;
            fclose($pipes[1]);
            return [proc_close($p), $output];
        } finally {
            if (is_resource($p)) {
                proc_terminate($p);
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                proc_close($p);
            }
        }
    }

    private function rejectedCli(string $name, array $tokens): array
    {
        $url = str_replace('/mrhbazhni_ops_c4b_test?', '/'.$name.'?', $this->baseUrl);
        if ($url === $this->baseUrl) throw new LogicException('Could not isolate redaction QA URL.');
        $old = getenv('OPS_DATABASE_URL');
        putenv('OPS_DATABASE_URL='.$url);
        try {
            $p = proc_open([PHP_BINARY, 'bin/console', '--no-ansi', '--no-interaction', '-vvv', ...$tokens],
                [['pipe','r'], ['pipe','w'], ['pipe','w']], $pipes);
        } finally { putenv('OPS_DATABASE_URL='.$old); }
        if (!is_resource($p)) throw new LogicException('Redaction QA command launch failed.');
        try {
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 15);
            stream_set_timeout($pipes[2], 15);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            if ($stdout === false || $stderr === false || stream_get_meta_data($pipes[1])['timed_out']
                || stream_get_meta_data($pipes[2])['timed_out']) throw new LogicException('Redaction QA output unavailable.');
            fclose($pipes[1]);
            fclose($pipes[2]);
            return [proc_close($p), $stdout, $stderr];
        } finally {
            if (is_resource($p)) {
                proc_terminate($p);
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                proc_close($p);
            }
        }
    }

    private function logContains(#[SensitiveParameter] string $value): bool
    {
        foreach (glob(dirname(__DIR__, 2).'/var/log/*.log') ?: [] as $file) {
            $content = file_get_contents($file);
            if ($content === false) throw new LogicException('Redaction QA log is unreadable.');
            if (str_contains($content, $value)) return true;
        }
        return false;
    }

    private function redactionMatrix(string $name, Connection $admin): void
    {
        foreach (['test', 'prod'] as $env) {
            $base = ['--env='.$env, 'ops:identity:bootstrap'];
            [$exit, $out, $err] = $this->rejectedCli($name, [...$base, '--does-not-exist']);
            $this->ok($exit !== 0 && str_contains($out.$err, 'The "--does-not-exist" option does not exist.'),
                'Normal unknown-option diagnostic changed.');
            $this->ok($env === 'test' ? $this->logContains('--does-not-exist') : str_contains($err, 'Error thrown while running command'),
                'Ordinary option did not reach the expected Monolog sink.');
            foreach (['--password', '--password-file', '--password-env', '--pass', '--passwd'] as $option) {
                foreach ([true, false] as $equals) {
                    $marker = 'C3_R2_CANARY_'.bin2hex(random_bytes(12));
                    $tokens = $equals ? [$option.'='.$marker] : [$option, $marker];
                    [$exit, $out, $err] = $this->rejectedCli($name, [...$base, ...$tokens]);
                    $this->ok($exit !== 0 && str_contains($out.$err, 'Unsupported sensitive command-line input.'),
                        'Sensitive option was not refused with a generic diagnostic.');
                    $this->ok(!str_contains($out,$marker) && !str_contains($err,$marker) && !$this->logContains($marker),
                        'Rejected sensitive option was reflected by an application sink.');
                    $this->state($admin, 0, false);
                    foreach (array_slice(self::TABLES, 1) as $table) {
                        $this->ok((int)$admin->fetchOne('SELECT COUNT(*) FROM '.$table) === 0, 'Rejected input wrote authentication state.');
                    }
                }
            }
            echo strtoupper($env)."_KERNEL_REJECTED_FORMS=10_PASS\n";
        }
        $marker = 'C3_R2_CANARY_'.bin2hex(random_bytes(12));
        [$exit, $out, $err] = $this->rejectedCli($name, ['--env=test', 'ops:identity:bootstrap', '--help', '--password='.$marker]);
        $this->ok($exit !== 0 && str_contains($out.$err, 'Unsupported sensitive command-line input.')
            && !str_contains($out.$err,$marker) && !$this->logContains($marker), 'Bootstrap help path leaked rejected input.');
        $this->state($admin, 0, false);
    }

    private function redactionEventOrder(): void
    {
        $kernel = new Kernel('test', false);
        try {
            $kernel->boot();
            $dispatcher = $kernel->getContainer()->get('event_dispatcher');
            $loggers = [];
            foreach ([ConsoleEvents::COMMAND, ConsoleEvents::ERROR, ConsoleEvents::TERMINATE] as $event) {
                $listeners = $dispatcher->getListeners($event);
                $first = $listeners[0] ?? null;
                $this->ok(is_array($first) && $first[0] instanceof OpsBootstrapConsoleSecretRedactor
                    && $dispatcher->getListenerPriority($event, $first) === 8192, 'Redactor is not the first effective Console listener.');
                foreach ($listeners as $listener) {
                    if (is_array($listener) && $listener[0] instanceof ErrorListener) {
                        $this->ok($dispatcher->getListenerPriority($event, $listener) === -128, 'Framework log order changed.');
                        $loggers[$event] = (new ReflectionProperty(ErrorListener::class, 'logger'))->getValue($listener[0]);
                    }
                }
            }
            $logger = $loggers[ConsoleEvents::ERROR] ?? null;
            if (!$logger instanceof Logger || $logger !== ($loggers[ConsoleEvents::TERMINATE] ?? null)) {
                throw new LogicException('Effective Console logger is not shared by ERROR and TERMINATE.');
            }
            $handler = new TestHandler();
            $logger->pushHandler($handler);
            try {
                $command = new Command('ops:identity:bootstrap');
                $output = new BufferedOutput();
                $ordinary = new ArgvInput(['console', 'ops:identity:bootstrap', '--does-not-exist']);
                foreach ([ConsoleEvents::ERROR, ConsoleEvents::TERMINATE] as $name) {
                    $handler->clear();
                    $control = $name === ConsoleEvents::ERROR
                        ? new ConsoleErrorEvent($ordinary, $output, new RuntimeException('Ordinary QA error.'), $command)
                        : new ConsoleTerminateEvent($command, $ordinary, $output, 1);
                    $dispatcher->dispatch($control, $name);
                    $records = $handler->getRecords();
                    $this->ok(count($records) === 1 && str_contains($records[0]->context['command'] ?? '', '--does-not-exist'),
                        'Ordinary input was not captured by the effective Monolog handler.');

                    $handler->clear();
                    $marker = 'C3_R2_CANARY_'.bin2hex(random_bytes(12));
                    $input = new ArgvInput(['console', 'ops:identity:bootstrap', '--password='.$marker]);
                    $sensitive = $name === ConsoleEvents::ERROR
                        ? new ConsoleErrorEvent($input, $output, new RuntimeException($marker), $command)
                        : new ConsoleTerminateEvent($command, $input, $output, 1);
                    $dispatcher->dispatch($sensitive, $name);
                    $this->ok($handler->getRecords() === [] && $sensitive->isPropagationStopped()
                        && $sensitive->getExitCode() !== 0, 'Sensitive input reached the effective Monolog handler.');
                    if ($sensitive instanceof ConsoleErrorEvent) {
                        $this->ok(!str_contains($sensitive->getError()->getMessage(), $marker)
                            && $sensitive->getError()->getPrevious() === null, 'Original exception would be reflected.');
                    }
                }
                $handler->clear();
                $other = new ConsoleErrorEvent(new ArgvInput(['console', 'list', '--password']), $output,
                    new RuntimeException('Unrelated QA error.'), new Command('list'));
                $dispatcher->dispatch($other, ConsoleEvents::ERROR);
                $this->ok(!$other->isPropagationStopped() && count($handler->getRecords()) === 1,
                    'Unrelated Console command diagnostics were changed.');
            } finally { $logger->popHandler(); }
            echo "SYMFONY_EVENT_ORDER=8192_BEFORE_FRAMEWORK_LOGGER_MINUS_128\nERROR_EVENT_LOG_SECRET=NO\nTERMINATE_EVENT_LOG_SECRET=NO\n";
        } finally { $kernel->shutdown(); }
    }

    private function webLogin(string $name, Connection $admin, #[SensitiveParameter] string $password): void
    {
        $url = str_replace('/mrhbazhni_ops_c4b_test?', '/'.$name.'?', $this->baseUrl);
        if ($url === $this->baseUrl) throw new LogicException('Could not isolate web QA URL.');
        $env = ['OPS_DATABASE_URL' => $url];
        foreach (['OPS_MFA_ENCRYPTION_KEY','OPS_MFA_REPLAY_KEY','OPS_RECOVERY_LOOKUP_KEY'] as $key) $env[$key] = base64_encode(random_bytes(32));
        $previous = [];
        foreach ($env as $k => $v) $previous[$k] = [getenv($k), $_ENV[$k] ?? null, $_SERVER[$k] ?? null];
        foreach ($env as $k => $v) { putenv($k.'='.$v); $_ENV[$k] = $_SERVER[$k] = $v; }

        $kernel = new Kernel('test', false);
        try {
            $kernel->boot();
            $c = $kernel->getContainer()->get('test.service_container');
            $clock = self::clock(); $c->set('clock', $clock);
            $client = new KernelBrowser($kernel, ['HTTPS'=>'on','HTTP_HOST'=>'ops.example.invalid','REMOTE_ADDR'=>'192.0.2.20']);
            $client->disableReboot();
            $login = static function () use ($client, $password): void {
                $client->request('GET', '/login');
                $csrf = $client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
                $client->request('POST', '/login', ['email'=>strtolower(self::EMAIL),'password'=>$password,'_csrf_token'=>$csrf]);
            };
            $login();
            $this->ok(RecoveryHttpFixture::location($client) === '/mfa/enroll', 'Bootstrap identity did not enter frozen enrollment.');
            $client->request('GET', '/_qa/denied');
            $this->ok($client->getResponse()->getStatusCode() === 403, 'Business route before enrollment.');
            $client->request('GET', '/mfa/enroll');
            $csrf = $client->getCrawler()->filter('input[name="_csrf_token"]')->first()->attr('value');
            $client->request('POST', '/mfa/enroll', ['_csrf_token'=>$csrf]);
            $client->request('GET', '/mfa/enroll');
            $secret = $client->getCrawler()->filter('code')->text();
            $factory = new Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpFactory('OPS QA','OPS QA',[],$clock);
            $identity = $c->get('test.ops_totp_factory')->forVerification($c->get(App\Security\Identity\OpsUserRepository::class)->findByCanonicalEmail(strtolower(self::EMAIL)));
            $code = static fn () => $factory->createTotpForUser($identity)->at($clock->now()->getTimestamp());
            $csrf = $client->getCrawler()->filter('form[action="/mfa/enroll/confirm"] input[name="_csrf_token"]')->attr('value');
            $client->request('POST','/mfa/enroll/confirm',['_auth_code'=>$code(),'_csrf_token'=>$csrf]);
            $this->ok(RecoveryHttpFixture::location($client) === '/login' && $admin->fetchOne('SELECT status FROM ops_mfa_totp') === 'ACTIVE',
                'Normal enrollment did not activate.');
            $clock->modify('+30 seconds');
            $login();
            $this->ok(RecoveryHttpFixture::location($client) === '/mfa/challenge', 'Fresh login did not require TOTP.');
            $client->request('GET','/mfa/challenge');
            $csrf = $client->getCrawler()->filter('form[action="/mfa/check"]:not(#saved-code-form) input[name="_csrf_token"]')->attr('value');
            $client->request('POST','/mfa/check',['_auth_code'=>$code(),'_csrf_token'=>$csrf]);
            $this->ok(RecoveryHttpFixture::location($client) === '/auth/mfa-complete', 'Normal TOTP did not complete.');
            $client->request('GET','/_qa/denied');
            $this->ok($client->getResponse()->getStatusCode() === 403, 'Business route after MFA.');
            sodium_memzero($secret);
        } finally {
            $kernel->shutdown();
            foreach ($previous as $k => [$process, $env, $server]) {
                putenv($process === false ? $k : $k.'='.$process);
                if ($env === null) unset($_ENV[$k]); else $_ENV[$k] = $env;
                if ($server === null) unset($_SERVER[$k]); else $_SERVER[$k] = $server;
            }
        }
    }

    public function run(): void
    {
        [$cliSchema, $admin, $runtime] = $this->newSchema('cli', true);
        $this->redactionMatrix($cliSchema, $admin);
        $this->redactionEventOrder();
        $service = self::service($runtime);
        foreach ([
            ['bad-address', 'QA', self::password()],
            [' '.self::EMAIL, 'QA', self::password()],
            [self::EMAIL, 'QA', 'short'],
            [self::EMAIL, 'QA', str_repeat('A', 129)],
            [self::EMAIL, 'QA', 'passwordpassword'],
            [self::EMAIL, str_repeat('x', 161), self::password()],
            [self::EMAIL, '   ', self::password()],
        ] as [$email,$display,$invalid]) $this->refused(fn () => $service->bootstrap($email,$display,$invalid));
        $this->state($admin, 0, false);

        [$exit, $out] = $this->cli($cliSchema, [PHP_BINARY, 'bin/console', 'ops:identity:bootstrap', '--no-interaction']);
        $this->ok($exit !== 0 && str_contains($out, 'interactive terminal'), 'Noninteractive command did not refuse.');
        [$exit, $out] = $this->cli($cliSchema, [PHP_BINARY, 'bin/console', 'ops:identity:bootstrap']);
        $this->ok($exit !== 0 && str_contains($out, 'interactive terminal'), 'Pipe without -n did not refuse.');
        $pty = ['python3', '-c', 'import os, pty, sys; sys.exit(os.waitstatus_to_exitcode(pty.spawn(sys.argv[1:])))',
            PHP_BINARY, 'bin/console', 'ops:identity:bootstrap', '--no-ansi'];
        $password = self::password()."Cafe\u{0301} ";
        $args = ['Email: '=>self::EMAIL,'Display name: '=>'Bootstrap QA','Password: '=>$password,'Confirm password: '=>$password.' '];
        [$exit,$out] = $this->cli($cliSchema, $pty, $args);
        $this->ok($exit !== 0 && str_contains($out,'Passwords did not match.') && !str_contains($out,$password), 'Exact hidden mismatch failed.');
        $this->state($admin, 0, false);
        $args['Confirm password: '] = $password;
        [$exit,$out] = $this->cli($cliSchema, $pty, $args);
        $row = $admin->fetchAssociative('SELECT * FROM ops_users');
        $this->ok($exit === 0 && str_contains($out,'Initial OPS identity created successfully.') && !str_contains($out,$password)
            && $row !== false && !str_contains($out,$row['password_hash']), 'Hidden interactive bootstrap did not succeed safely.');
        $this->ok($row['email'] === self::EMAIL && $row['email_canonical'] === strtolower(self::EMAIL)
            && $row['status'] === 'ACTIVE' && (int)$row['security_version'] === 1
            && $row['display_name'] === 'Bootstrap QA' && $row['last_login_at'] === null && $row['credentials_changed_at'] === null,
            'Invalid bootstrap identity shape.');
        $this->ok(password_verify(Normalizer::normalize($password),$row['password_hash']) &&
            !password_verify(trim(Normalizer::normalize($password)),$row['password_hash']), 'Password boundary or NFC policy lost.');
        $unique = false;
        try {
            $admin->executeStatement("INSERT INTO ops_users (email,email_canonical,password_hash,status,display_name,created_at,updated_at)
                SELECT LOWER(email),email_canonical,'fixture','ACTIVE','QA',created_at,updated_at FROM ops_users");
        } catch (Doctrine\DBAL\Exception\UniqueConstraintViolationException) { $unique = true; }
        $this->ok($unique, 'Canonical uniqueness was not enforced.');
        $this->state($admin, 1, true);
        foreach (array_slice(self::TABLES,1) as $t) $this->ok((int)$admin->fetchOne('SELECT COUNT(*) FROM '.$t) === 0, 'Bootstrap wrote outside identity scope.');
        $this->refused(fn () => $service->bootstrap(self::EMAIL,'Second QA',self::password()));
        $this->webLogin($cliSchema,$admin,$password);
        foreach (glob(dirname(__DIR__, 2).'/var/log/*.log') ?: [] as $log) {
            $contents = file_get_contents($log);
            $this->ok($contents !== false && !str_contains($contents,$password) &&
                !str_contains($contents,$row['password_hash']), 'Bootstrap material was logged.');
        }
        echo "TTY_HIDDEN_AND_FIRST_LOGIN=PASS\n";

        [, $down, $db] = $this->newSchema('downgrade');
        foreach (self::migration($down,self::VERSIONS[7],'down') as $sql) $down->executeStatement($sql);
        $this->ok(!$down->createSchemaManager()->tablesExist(['ops_identity_bootstrap']), 'Pristine downgrade did not drop table.');
        foreach (self::migration($down,self::VERSIONS[7],'up') as $sql) $down->executeStatement($sql);
        $this->state($down,0,false);
        $queued = self::migration($down,self::VERSIONS[7],'down');
        self::service($db)->bootstrap(self::EMAIL,'Downgrade QA',self::password());
        try { self::migration($down,self::VERSIONS[7],'down'); throw new LogicException('Consumed downgrade allowed.'); }
        catch (AbortMigration) { ++$this->checks; }
        $blocked = false;
        try { foreach ($queued as $sql) $down->executeStatement($sql); }
        catch (Doctrine\DBAL\Exception) { $blocked = true; }
        $this->ok($blocked, 'Downgrade racing with consumption did not stop.');
        $this->state($down,1,true);
        $down->executeStatement('DELETE FROM ops_users');
        $this->refused(fn () => self::service($db)->bootstrap(self::EMAIL,'Consumed empty QA',self::password()));
        $this->state($down,0,true);
        echo "MIGRATION_UP_DOWN_UP_AND_CONSUMED_REFUSAL=PASS\n";

        [, $admin, $db] = $this->newSchema('rollback');
        $db->afterReplacementIo = static function ($sql): void {
            if (str_starts_with($sql,'UPDATE ops_identity_bootstrap')) throw new RuntimeException('Synthetic rollback.');
        };
        $this->refused(fn () => self::service($db)->bootstrap(self::EMAIL,'Rollback QA',self::password()));
        $this->state($admin,0,false);
        $db->afterReplacementIo = static function ($sql): void {
            if (str_starts_with($sql, 'INSERT INTO ops_security_audit_events')) throw new RuntimeException('Synthetic audit failure.');
        };
        $this->refused(fn () => self::service($db)->bootstrap(self::EMAIL,'Audit rollback QA',self::password()));
        $this->state($admin,0,false);
        $db->afterReplacementIo = null;
        $db->loseNextCommitAck = true;
        $this->refused(fn () => self::service($db)->bootstrap(self::EMAIL,'Lost ACK QA',self::password()));
        $this->state($admin,1,true);
        $this->refused(fn () => self::service($db)->bootstrap(self::EMAIL,'Ambiguous retry QA',self::password()));
        echo "DEFINITE_ROLLBACK_AND_AMBIGUOUS_COMMIT=PASS\n";

        [, $admin, $db] = $this->newSchema('preexisting');
        $admin->executeStatement("INSERT INTO ops_users (email,email_canonical,password_hash,status,display_name,created_at,updated_at)
            VALUES ('preexisting@example.invalid','preexisting@example.invalid','fixture','SUSPENDED','QA',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $this->refused(fn () => self::service($db)->bootstrap(self::EMAIL,'Preexisting QA',self::password()));
        $this->state($admin,1,false);
        [, $admin, $db] = $this->newSchema('missing');
        $admin->executeStatement('DELETE FROM ops_identity_bootstrap');
        $this->refused(fn () => self::service($db)->bootstrap(self::EMAIL,'Missing QA',self::password()));
        $this->ok((int)$admin->fetchOne('SELECT COUNT(*) FROM ops_identity_bootstrap') === 0 &&
            (int)$admin->fetchOne('SELECT COUNT(*) FROM ops_users') === 0, 'Missing singleton recreated.');
        echo "PREEXISTING_AND_MISSING_SINGLETON_REFUSED=PASS\n";

        $this->concurrency();
        echo "C3_REAL_ASSERTIONS=".$this->checks."\n";
    }

    public function cleanup(): void
    {
        foreach ($this->owned as $name) {
            if (!str_starts_with($name, 'mrhbazhni_c3_qa_'.$this->run.'_')) throw new LogicException('Cannot prove schema ownership.');
            $this->admin->executeStatement('DROP DATABASE '.$name);
        }
        $this->ok((int)$this->admin->fetchOne("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE 'mrhbazhni_c3_qa_%'") === 0,
            'C3 disposable schemas remain.');
        echo "C3_QA_SCHEMAS_REMAINING=0\n";
    }
}

$qa = new BootstrapQa();
$status = 0;
try {
    if (($argv[1] ?? '') === '--worker') $qa->worker($argv[2] ?? '');
    else $qa->run();
} catch (Throwable $error) {
    fwrite(STDERR, "C3_QA_FAILED: ".($error instanceof LogicException ? $error->getMessage() : get_class($error))."\n");
    $status = 1;
} finally {
    if (($argv[1] ?? '') !== '--worker') $qa->cleanup();
}
exit($status);
