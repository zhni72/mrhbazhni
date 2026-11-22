<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Domain;

final class AuthoritativeTourTypeResolver
{
    public static function resolve(mixed $productType, mixed $experienceType): string
    {
        if ($productType === 'simple' && $experienceType === 'organized_trip') return 'ORGANIZED';
        if ($productType === 'tour' && ($experienceType === '' || $experienceType === null)) return 'CLASSIC';
        return 'UNKNOWN';
    }
}
