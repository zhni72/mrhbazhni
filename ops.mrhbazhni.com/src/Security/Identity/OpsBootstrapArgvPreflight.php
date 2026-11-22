<?php

declare(strict_types=1);

namespace App\Security\Identity;

final class OpsBootstrapArgvPreflight
{
    private const COMMAND = ['ops', 'identity', 'bootstrap'];
    private const OPTIONS = ['--password', '--password-file', '--password-env', '--pass', '--passwd'];
    private const WHITESPACE = " \t\n\r\v\f";

    public static function rejects(#[\SensitiveParameter] array $argv): bool
    {
        $bootstrap = $sensitive = false;
        foreach ($argv as $position => $raw) {
            if ($position === 0 || !is_string($raw)) continue;

            // Classification only: neither the original argv nor any value is passed back to Symfony.
            $token = trim($raw, self::WHITESPACE);
            $equals = strpos($token, '=');
            $name = $equals === false ? $token : rtrim(substr($token, 0, $equals), self::WHITESPACE);
            $sensitive = $sensitive || in_array(strtolower($name), self::OPTIONS, true);
            $bootstrap = $bootstrap || ($equals === false && self::isBootstrapCandidate($token));
            if ($bootstrap && $sensitive) return true;
        }
        return false;
    }

    private static function isBootstrapCandidate(string $token): bool
    {
        $parts = explode(':', strtolower($token));
        if (count($parts) !== count(self::COMMAND)) return false;
        foreach (self::COMMAND as $index => $segment) {
            if ($parts[$index] === '' || !str_starts_with($segment, $parts[$index])) return false;
        }
        return true;
    }
}
