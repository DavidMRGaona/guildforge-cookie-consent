<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Integration\Services;

use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Application\Cookies\Services\CookieDeclarationRegistryInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Cookies\Enums\CookieType;
use App\Infrastructure\Cookies\CookieDeclarationRegistry;
use Illuminate\Support\Str;
use Modules\CookieConsent\Application\Services\DeclaredCookieSynchronizerInterface;
use Modules\CookieConsent\Database\Seeders\DefaultCategoriesSeeder;
use Modules\CookieConsent\Infrastructure\Cookies\ModuleCookies;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieCategoryModel;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieModel;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieScriptModel;
use Modules\CookieConsent\Infrastructure\Services\BannerTextDefaults;
use Tests\Support\Modules\ModuleTestCase;

final class ModuleCookiesTest extends ModuleTestCase
{
    protected ?string $moduleName = 'cookie-consent';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        require_once dirname(__DIR__, 3).'/database/seeders/DefaultCategoriesSeeder.php';
        $this->seed(DefaultCategoriesSeeder::class);
    }

    public function test_the_cookie_that_keeps_the_choice_is_declared_as_necessary(): void
    {
        $cookie = $this->declared()['guildforge_cookie_consent'] ?? null;

        $this->assertInstanceOf(DeclaredCookieDTO::class, $cookie);
        $this->assertSame('necessary', $cookie->categorySlug);
        $this->assertSame('1 año', $cookie->duration);
        $this->assertSame('Guarda la elección sobre las cookies, para no preguntar en cada visita.', $cookie->purpose);
    }

    public function test_the_banner_lists_it_among_the_necessary_ones(): void
    {
        $this->app->forgetInstance(CookieDeclarationRegistryInterface::class);
        $this->app->make(DeclaredCookieSynchronizerInterface::class)->sync();

        $this->assertSame(
            CookieCategoryModel::query()->where('slug', 'necessary')->value('id'),
            CookieModel::query()->where('name', 'guildforge_cookie_consent')->value('category_id'),
        );
    }

    public function test_the_cookies_of_an_injected_script_are_declared_and_the_ones_nothing_sets_are_not(): void
    {
        $this->cookie('_ga', 'analytics');
        $this->cookie('_ga_off', 'analytics', isActive: false);
        // Left behind by a module that is no longer running
        $this->cookie('old_guest_cookie', 'preferences');
        $this->assertArrayNotHasKey('_ga', $this->declared());

        $this->script('analytics');
        $declared = $this->declared();

        $this->assertArrayHasKey('_ga', $declared);
        $this->assertSame('analytics', $declared['_ga']->categorySlug);
        $this->assertSame(CookieType::ThirdParty, $declared['_ga']->type);
        $this->assertSame('Example provider', $declared['_ga']->provider);
        $this->assertArrayNotHasKey('_ga_off', $declared);
        $this->assertArrayNotHasKey('old_guest_cookie', $declared);
    }

    public function test_a_necessary_cookie_written_down_in_the_panel_is_declared_without_scripts(): void
    {
        $this->cookie('proxy_affinity', 'necessary');
        $this->cookie('proxy_off', 'necessary', isActive: false);

        $declared = $this->declared();

        $this->assertSame('necessary', $declared['proxy_affinity']->categorySlug);
        $this->assertArrayNotHasKey('proxy_off', $declared);
    }

    public function test_what_is_written_down_in_the_panel_never_replaces_what_was_declared(): void
    {
        // The copies the sync keeps in the panel, whether their owner declares before or after this module
        $this->cookie('guildforge_cookie_consent', 'necessary');
        $this->cookie('declared_before', 'necessary');
        $this->cookie('declared_after', 'necessary');
        $registry = new CookieDeclarationRegistry;
        $registry->declare(new DeclaredCookieDTO('declared_before', 'necessary', 'Owner', 'Words of its owner', '1 day'));

        $this->app->make(ModuleCookies::class)->declareIn($registry);
        $registry->declare(new DeclaredCookieDTO('declared_after', 'necessary', 'Owner', 'Words of its owner', '1 day'));

        $purposes = array_column($registry->all(), 'purpose', 'name');
        $this->assertSame('Words of its owner', $purposes['declared_before']);
        $this->assertSame('Words of its owner', $purposes['declared_after']);
        $this->assertSame('Guarda la elección sobre las cookies, para no preguntar en cada visita.', $purposes['guildforge_cookie_consent']);
        $this->assertCount(3, $registry->all());
    }

    public function test_with_a_tag_manager_every_cookie_written_down_is_declared(): void
    {
        $this->cookie('_ads', 'marketing');
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('cookie-consent.gtm_enabled', '1');
        $settings->set('cookie-consent.gtm_container_id', 'GTM-ABC1234');

        $this->assertArrayHasKey('_ads', $this->declared());
    }

    public function test_the_default_text_says_only_what_holds_on_any_site(): void
    {
        $this->assertSame(
            'Este sitio usa las cookies necesarias para funcionar. Si hay otras, solo se guardan si las aceptas.',
            BannerTextDefaults::for('banner_description'),
        );
        // The banner's own fallback, drawn when the configuration does not arrive
        $this->assertStringContainsString(
            BannerTextDefaults::for('banner_description'),
            (string) file_get_contents(dirname(__DIR__, 3).'/resources/js/components/CookieBanner.vue'),
        );
    }

    /**
     * @return array<string, DeclaredCookieDTO>
     */
    private function declared(): array
    {
        // The declaration runs when the registry is resolved: afresh, so it reads what the test wrote
        $this->app->forgetInstance(CookieDeclarationRegistryInterface::class);
        $byName = [];

        foreach ($this->app->make(CookieDeclarationRegistryInterface::class)->all() as $cookie) {
            $byName[$cookie->name] = $cookie;
        }

        return $byName;
    }

    private function cookie(string $name, string $category, bool $isActive = true): void
    {
        CookieModel::query()->create([
            'id' => (string) Str::uuid(),
            'category_id' => CookieCategoryModel::query()->where('slug', $category)->value('id'),
            'name' => $name,
            'provider' => 'Example provider',
            'purpose' => 'Purpose',
            'type' => 'third_party',
            'is_active' => $isActive,
        ]);
    }

    private function script(string $category): void
    {
        CookieScriptModel::query()->create([
            'id' => (string) Str::uuid(),
            'category_id' => CookieCategoryModel::query()->where('slug', $category)->value('id'),
            'name' => 'Example',
            'script_head' => '<script>window.example = true;</script>',
            'sort_order' => 1,
            'is_active' => true,
        ]);
    }
}
