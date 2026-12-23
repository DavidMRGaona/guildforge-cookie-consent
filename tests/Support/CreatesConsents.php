<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Support;

use Illuminate\Support\Str;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieConsentModel;

trait CreatesConsents
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    private function consent(?string $userId = null, array $attributes = []): CookieConsentModel
    {
        return CookieConsentModel::query()->create([
            'visitor_id' => (string) Str::uuid(),
            'user_id' => $userId,
            'ip_hash' => hash('sha256', '203.0.113.7'),
            'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
            'preferences' => ['necessary' => true, 'analytics' => false],
            'config_version' => 3,
            'consent_method' => 'banner',
            'consented_at' => now(),
            'expires_at' => now()->addYear(),
            ...$attributes,
        ]);
    }
}
