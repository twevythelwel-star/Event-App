<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The kinds of food businesses EventBite supports, declared on the host application and carried
 * onto the organizer. The type drives type-specific rules (for example home-based operations get
 * location privacy and food-safety handling) and helps discovery group vendors correctly.
 */
enum BusinessType: string
{
    case ESTABLISHED_RESTAURANT = 'established_restaurant';
    case STARTUP_RESTAURANT = 'startup_restaurant';
    case HOME_BASED_FOOD = 'home_based_food';
    case POP_UP_VENDOR = 'pop_up_vendor';
    case CULTURAL_FOOD_SPECIALIST = 'cultural_food_specialist';
    case INDEPENDENT_CHEF_CATERER = 'independent_chef_caterer';

    public function label(): string
    {
        return match ($this) {
            self::ESTABLISHED_RESTAURANT => 'Established restaurant',
            self::STARTUP_RESTAURANT => 'Startup restaurant',
            self::HOME_BASED_FOOD => 'Home-based food business',
            self::POP_UP_VENDOR => 'Pop-up kitchen / vendor',
            self::CULTURAL_FOOD_SPECIALIST => 'Cultural food specialist',
            self::INDEPENDENT_CHEF_CATERER => 'Independent chef / caterer',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ESTABLISHED_RESTAURANT => 'An operating restaurant wanting more visibility, online ordering, promotions and customer loyalty.',
            self::STARTUP_RESTAURANT => 'A newly opened restaurant or food business that needs exposure, customers, reviews and affordable marketing.',
            self::HOME_BASED_FOOD => 'An independent cook preparing approved home-based food operations, with location privacy and food-safety requirements.',
            self::POP_UP_VENDOR => 'A temporary food business: pop-up kitchens, weekend vendors, market stalls and rotating food concepts.',
            self::CULTURAL_FOOD_SPECIALIST => 'Traditional cuisine, regional dishes, family recipes and cultural food experiences.',
            self::INDEPENDENT_CHEF_CATERER => 'Private chefs, personal cooks, catering services and culinary entrepreneurs.',
        };
    }

    /** Whether the business operates from a private home (location privacy applies). */
    public function isHomeBased(): bool
    {
        return $this === self::HOME_BASED_FOOD;
    }

    /**
     * Options for select inputs: stored value => label.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function tryFromValue(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }
}
