<?php

declare(strict_types=1);

namespace App\Tours\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class TourCatalogPage
{
    /** @param list<AuthoritativeTour> $items */
    public function __construct(public array $items, public ?string $nextCursor)
    {
        WireFormat::cursor($nextCursor);
        if (count($items) > 100 || !array_is_list($items)) WireFormat::reject();
        $ids = [];
        foreach ($items as $item) {
            if (!$item instanceof AuthoritativeTour || isset($ids[$item->data->id])) WireFormat::reject();
            $ids[$item->data->id] = true;
        }
    }
}
