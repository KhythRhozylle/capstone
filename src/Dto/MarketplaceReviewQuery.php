<?php

namespace App\Dto;

use App\Enum\MarketplaceProductStatus;
use Symfony\Component\Validator\Constraints as Assert;

readonly class MarketplaceReviewQuery
{
    public function __construct(
        #[Assert\Choice(callback: [self::class, 'statuses'])]
        public string $status = 'pending',
        #[Assert\Range(min: 1, max: 1_000_000)]
        public int $page = 1,
    ) {
    }

    /** @return list<string> */
    public static function statuses(): array
    {
        return array_map(static fn (MarketplaceProductStatus $status) => $status->value, MarketplaceProductStatus::cases());
    }
}
