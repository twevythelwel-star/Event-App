<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The event categories hosts choose from, stored as the event's category text (decision 0015).
 *
 * The first nine are the categories the event forms always offered; the rest were added so the owner's category
 * set (food and beverage festivals through tourism and hospitality) has a home. directoryKeys() maps that set onto
 * these values for the directory import and the demo seeders, with the event type that narrows it.
 */
enum EventCategory: string
{
    case COMMUNITY = 'Community';
    case FOOD = 'Food';
    case MUSIC = 'Music';
    case CULTURE = 'Culture';
    case SPORTS = 'Sports';
    case FUNDRAISER = 'Fundraiser';
    case MARKET = 'Market';
    case WORKSHOP = 'Workshop';
    case FAMILY = 'Family';
    case AGRICULTURE = 'Agriculture';
    case RELIGIOUS = 'Religious';
    case BUSINESS = 'Business';
    case NIGHTLIFE = 'Nightlife';
    case TOURISM = 'Tourism';
    case OTHER = 'Other';

    public function label(): string
    {
        return match ($this) {
            self::FOOD => 'Food & drink',
            self::CULTURE => 'Arts & culture',
            self::FUNDRAISER => 'Charity & fundraising',
            self::FAMILY => 'Family entertainment',
            self::AGRICULTURE => 'Agricultural exhibitions',
            self::RELIGIOUS => 'Religious gatherings',
            self::BUSINESS => 'Business & networking',
            self::NIGHTLIFE => 'Nightlife & social',
            self::TOURISM => 'Tourism & hospitality',
            default => $this->value,
        };
    }

    /**
     * The options for the event forms' category select: stored value => label.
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

    /**
     * The owner's category keys, each with the stored category and the event type that narrows it.
     *
     * @return array<string, array{category: self, event_type: ?string}>
     */
    public static function directoryKeys(): array
    {
        return [
            'food_beverage_festival' => ['category' => self::FOOD, 'event_type' => 'Food Festival'],
            'cultural_celebration' => ['category' => self::CULTURE, 'event_type' => 'Cultural Festival'],
            'concert' => ['category' => self::MUSIC, 'event_type' => 'Concert'],
            'music_festival' => ['category' => self::MUSIC, 'event_type' => 'Live Music'],
            'community' => ['category' => self::COMMUNITY, 'event_type' => 'Community Gathering'],
            'sporting' => ['category' => self::SPORTS, 'event_type' => null],
            'family_entertainment' => ['category' => self::FAMILY, 'event_type' => 'Family Event'],
            'agricultural_exhibition' => ['category' => self::AGRICULTURE, 'event_type' => null],
            'food_market' => ['category' => self::MARKET, 'event_type' => 'Market or Vendor Event'],
            'charity' => ['category' => self::FUNDRAISER, 'event_type' => 'Fundraiser'],
            'religious_gathering' => ['category' => self::RELIGIOUS, 'event_type' => 'Religious or Spiritual Gathering'],
            'business_networking' => ['category' => self::BUSINESS, 'event_type' => 'Networking'],
            'nightlife_social' => ['category' => self::NIGHTLIFE, 'event_type' => null],
            'tourism_hospitality' => ['category' => self::TOURISM, 'event_type' => null],
        ];
    }
}
