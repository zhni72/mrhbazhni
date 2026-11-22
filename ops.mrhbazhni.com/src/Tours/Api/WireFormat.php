<?php

declare(strict_types=1);

namespace App\Tours\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class WireFormat
{
    public static function reject(): never { throw new ToursApiException(ApiErrorCode::INVALID_RESPONSE); }

    public static function object(#[\SensitiveParameter] mixed $value, array $required, array $optional = []): array
    {
        if (!is_array($value) || array_is_list($value)
            || array_diff($required, array_keys($value)) !== []
            || array_diff(array_keys($value), [...$required, ...$optional]) !== []) self::reject();
        return $value;
    }

    public static function id(#[\SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $value)) self::reject();
        return $value;
    }

    public static function revision(#[\SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $value)) self::reject();
        return $value;
    }

    public static function operationId(#[\SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $value)) self::reject();
        return $value;
    }

    public static function text(#[\SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A(?!\s*\z)[^\x00-\x1F\x7F]{1,200}\z/uD', $value)) self::reject();
        return $value;
    }

    public static function status(#[\SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[a-z][a-z_]{0,31}\z/D', $value)) self::reject();
        return $value;
    }

    public static function positive(#[\SensitiveParameter] mixed $value): int
    {
        if (!is_int($value) || $value < 1 || $value > 2147483647) self::reject();
        return $value;
    }

    public static function money(#[\SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/D', $value)) self::reject();
        return $value;
    }

    public static function clock(#[\SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z/D', $value)) self::reject();
        return $value;
    }

    public static function date(#[\SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $value)
            || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) self::reject();
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) self::reject();
        return $value;
    }

    public static function timestamp(#[\SensitiveParameter] mixed $value): \DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/D', $value)) self::reject();
        self::date(substr($value, 0, 10));
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d\TH:i:s.u\Z') !== $value) self::reject();
        return $date;
    }

    public static function cursor(#[\SensitiveParameter] mixed $value): ?string
    {
        if ($value !== null && (!is_string($value) || !preg_match('/\A[A-Za-z0-9_-]{1,512}\z/D', $value))) self::reject();
        return $value;
    }

    public static function items(#[\SensitiveParameter] mixed $value, int $maximum = 1000): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $maximum) self::reject();
        return $value;
    }
}
