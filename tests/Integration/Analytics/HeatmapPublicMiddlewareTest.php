<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Integration\Analytics;

use App\Application\Analytics\Services\PublicMiddlewareRegistryInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Infrastructure\Analytics\AnalyticsHeatmapRule;
use Modules\CookieConsent\CookieConsentServiceProvider;
use Modules\CookieConsent\Http\Middleware\InjectCookieScripts;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The banner's middleware sits in the `web` group; declared public (core#998), it must not make
 * every page count as one that may refuse guests.
 */
final class HeatmapPublicMiddlewareTest extends ModuleTestCase
{
    protected ?string $moduleName = 'cookie-consent';

    protected bool $autoEnableModule = true;

    public function test_the_provider_declares_its_script_injector_as_public(): void
    {
        $this->assertSame([InjectCookieScripts::class], (new CookieConsentServiceProvider($this->app))->publicMiddleware());
    }

    public function test_the_declaration_reaches_the_core(): void
    {
        $this->assertContains(InjectCookieScripts::class, app(PublicMiddlewareRegistryInterface::class)->classes());
    }

    public function test_a_public_page_may_carry_a_heatmap_with_the_module_enabled(): void
    {
        $pattern = AnalyticsPathPattern::tryFrom('/eventos');
        $this->assertNotNull($pattern);

        $this->assertNull(app(AnalyticsHeatmapRule::class)->refusal($pattern));
    }
}
