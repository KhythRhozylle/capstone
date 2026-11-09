<?php

namespace App\Enum;

enum MarketplaceCategory: string
{
    case Electronics = 'electronics';
    case Books = 'books';
    case Clothing = 'clothing';
    case Food = 'food';
    case Home = 'home';
    case Sports = 'sports';
    case Handmade = 'handmade';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Electronics => 'Electronics',
            self::Books => 'Books & school supplies',
            self::Clothing => 'Clothing & accessories',
            self::Food => 'Food & drinks',
            self::Home => 'Home & living',
            self::Sports => 'Sports & outdoors',
            self::Handmade => 'Handmade & crafts',
            self::Other => 'Other',
        };
    }
}
