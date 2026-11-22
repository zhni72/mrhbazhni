<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class RecoveryHttpFixture
{
    public const PASSWORD = 'Synthetic restricted recovery QA only';
    public const NOW = '2026-11-06T12:00:00.123456Z';

    public static function login(KernelBrowser $client, string $email): void
    {
        $client->request('GET', '/login');
        $csrf = $client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
        $client->request('POST', '/login', ['email' => $email, 'password' => self::PASSWORD, '_csrf_token' => $csrf]);
    }

    public static function prepare(KernelBrowser $client, string $email): string
    {
        self::login($client, $email);
        if (self::location($client) !== '/mfa/challenge') throw new \LogicException('QA intermediate login did not start.');
        $client->request('GET', '/mfa/challenge');
        $csrf = $client->getCrawler()->filter('#saved-code-form input[name="_csrf_token"]')->attr('value');
        return $csrf ?? throw new \LogicException('QA challenge has no recovery CSRF token.');
    }

    public static function submit(KernelBrowser $client, #[\SensitiveParameter] string $code, ?string $csrf, array $extra = [], string $path = '/mfa/check'): void
    {
        $fields = $extra + ['_ops_factor' => 'saved-code', '_auth_code' => $code];
        if ($csrf !== null) $fields['_csrf_token'] = $csrf;
        $client->request('POST', $path, $fields);
    }

    public static function location(KernelBrowser $client): ?string
    {
        $header = $client->getResponse()->headers->get('Location');
        return $header !== null ? parse_url($header, PHP_URL_PATH) : null;
    }
}
