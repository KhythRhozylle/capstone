<?php

namespace App\Dto;

use App\Enum\MarketplaceCategory;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

readonly class MarketplaceQuery
{
    private const PRICE_PATTERN = '/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/D';

    public function __construct(
        #[Assert\Length(max: 120)]
        public string $q = '',
        #[Assert\Length(max: 40)]
        public string $category = '',
        #[Assert\Regex(pattern: self::PRICE_PATTERN, message: 'Enter a price from 0 to 99,999,999.99 with at most two decimal places.')]
        public string $minPrice = '',
        #[Assert\Regex(pattern: self::PRICE_PATTERN, message: 'Enter a price from 0 to 99,999,999.99 with at most two decimal places.')]
        public string $maxPrice = '',
        #[Assert\Range(min: 1, max: 1_000_000)]
        public int $page = 1,
    ) {
    }

    #[Assert\Callback]
    public function validateFilters(ExecutionContextInterface $context): void
    {
        if ('' !== $this->category && null === MarketplaceCategory::tryFrom($this->category)) {
            $context->buildViolation('Choose an available product category.')->atPath('category')->addViolation();
        }
        if (1 === preg_match(self::PRICE_PATTERN, $this->minPrice) && 1 === preg_match(self::PRICE_PATTERN, $this->maxPrice)
            && self::minorUnits($this->minPrice) > self::minorUnits($this->maxPrice)) {
            $context->buildViolation('Maximum price must be at least the minimum price.')->atPath('maxPrice')->addViolation();
        }
    }

    private static function minorUnits(string $price): int
    {
        [$whole, $fraction] = array_pad(explode('.', $price, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
