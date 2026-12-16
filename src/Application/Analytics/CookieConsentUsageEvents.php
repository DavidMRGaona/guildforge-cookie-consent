<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Application\Analytics;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Domain\Analytics\Enums\UsageEventSource;

/**
 * What the module tells the site's usage analytics (core#943). Only closed choices, counts in
 * buckets and yes or no: never the visitor, the address, the browser, the account or the slug of
 * a category.
 */
final class CookieConsentUsageEvents
{
    public const string CHOICE_MADE = 'cookie-consent.choice.made';

    public const string PREFERENCES_OPENED = 'cookie-consent.preferences.opened';

    public const string BANNER_SHOWN = 'cookie-consent.banner.shown';

    public const string CHOICE_ACCEPT_ALL = 'accept_all';

    public const string CHOICE_REJECT_ALL = 'reject_all';

    public const string CHOICE_CUSTOM = 'custom';

    public const string SURFACE_BANNER = 'banner';

    public const string SURFACE_PREFERENCES = 'preferences';

    public const string SURFACE_OTHER = 'other';

    /** The places the browser says a choice was made from; anything else is `other`. */
    public const array CLIENT_SURFACES = [self::SURFACE_BANNER, self::SURFACE_PREFERENCES];

    /**
     * @return list<UsageEventDefinitionDTO>
     */
    public static function definitions(): array
    {
        return [
            new UsageEventDefinitionDTO(self::CHOICE_MADE, 'Elección de cookies guardada', [
                'choice' => UsagePropertyDTO::choice([self::CHOICE_ACCEPT_ALL, self::CHOICE_REJECT_ALL, self::CHOICE_CUSTOM]),
                'categories_bucket' => UsagePropertyDTO::bucket(),
                'first' => UsagePropertyDTO::boolean(),
                'surface' => UsagePropertyDTO::choice([self::SURFACE_BANNER, self::SURFACE_PREFERENCES, self::SURFACE_OTHER]),
            ]),
            new UsageEventDefinitionDTO(self::PREFERENCES_OPENED, 'Preferencias de cookies abiertas', [
                'via' => UsagePropertyDTO::choice(['banner', 'floating', 'link', 'anchor']),
            ], UsageEventSource::Browser),
            new UsageEventDefinitionDTO(self::BANNER_SHOWN, 'Banner de cookies mostrado', [], UsageEventSource::Browser),
        ];
    }

    /**
     * What was chosen, from the optional categories offered: none accepted is `reject_all`
     * (also when there are no optional categories at all), all accepted is `accept_all`, and
     * anything else is `custom`.
     */
    public static function choice(int $optional, int $accepted): string
    {
        if ($accepted === 0) {
            return self::CHOICE_REJECT_ALL;
        }

        return $accepted >= $optional ? self::CHOICE_ACCEPT_ALL : self::CHOICE_CUSTOM;
    }

    public static function surface(?string $reported): string
    {
        return in_array($reported, self::CLIENT_SURFACES, true) ? $reported : self::SURFACE_OTHER;
    }
}
