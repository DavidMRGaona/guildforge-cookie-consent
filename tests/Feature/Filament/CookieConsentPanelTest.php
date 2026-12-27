<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Feature\Filament;

use App\Application\Services\SettingsServiceInterface;
use App\Filament\Pages\ModuleSettingsPage;
use App\Filament\Pages\ModulesPage;
use App\Http\Rules\HexColourFormat;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\CookieConsent\Application\Services\BannerConfigServiceInterface;
use Modules\CookieConsent\Application\Services\ConsentServiceInterface;
use Modules\CookieConsent\CookieConsentServiceProvider;
use Modules\CookieConsent\Filament\Pages\CookieConsentSettings;
use Modules\CookieConsent\Filament\Resources\CookieCategoryResource;
use Modules\CookieConsent\Filament\Resources\CookieCategoryResource\Pages\CreateCookieCategory;
use Modules\CookieConsent\Filament\Resources\CookieCategoryResource\Pages\EditCookieCategory;
use Modules\CookieConsent\Filament\Resources\CookieCategoryResource\Pages\ListCookieCategories;
use Modules\CookieConsent\Filament\Resources\CookieCategoryResource\RelationManagers\CookiesRelationManager;
use Modules\CookieConsent\Filament\Resources\CookieCategoryResource\RelationManagers\ScriptsRelationManager;
use Modules\CookieConsent\Filament\Resources\CookieConsentResource;
use Modules\CookieConsent\Filament\Resources\CookieConsentResource\Pages\ListCookieConsents;
use Modules\CookieConsent\Filament\Resources\CookieConsentResource\Pages\ViewCookieConsent;
use Modules\CookieConsent\Filament\Widgets\ConsentStatsWidget;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieCategoryModel;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieConsentModel;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieModel;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieScriptModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

final class CookieConsentPanelTest extends ModuleTestCase
{
    private const string VISITOR_ID = '6f1c2a3b-4d5e-4f60-8a71-92b3c4d5e6f7';

    use InteractsWithModulePanel;

    protected ?string $moduleName = 'cookie-consent';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel(
            [CookieCategoryResource::class, CookieConsentResource::class],
            [CookieConsentSettings::class],
        );
        $this->actingAsPanelAdmin();
    }

    public function test_category_pages_render(): void
    {
        $category = $this->category();

        Livewire::test(ListCookieCategories::class)->assertOk()->assertCanSeeTableRecords([$category]);
        Livewire::test(CreateCookieCategory::class)->assertOk();
        Livewire::test(EditCookieCategory::class, ['record' => $category->getRouteKey()])
            ->assertOk()
            ->assertFormSet(['name' => $category->name]);
    }

    public function test_renaming_a_category_keeps_its_slug(): void
    {
        $custom = $this->newCategory('custom', isSystem: false);

        Livewire::test(EditCookieCategory::class, ['record' => $custom->getRouteKey()])
            ->fillForm(['name' => 'A completely new name'])
            ->assertFormSet(['slug' => 'test-custom']);
    }

    public function test_the_slug_is_proposed_from_the_name_when_creating_a_category(): void
    {
        Livewire::test(CreateCookieCategory::class)
            ->fillForm(['name' => 'Social media'])
            ->assertFormSet(['slug' => 'social-media']);
    }

    public function test_deleting_a_category_asks_visitors_again(): void
    {
        $custom = $this->newCategory('custom', isSystem: false);
        $before = $this->configVersion();

        Livewire::test(ListCookieCategories::class)->callTableAction('delete', $custom);

        $this->assertModelMissing($custom);
        $this->assertGreaterThan($before, $this->configVersion());
    }

    public function test_deleting_a_category_from_its_edit_page_asks_visitors_again(): void
    {
        $custom = $this->newCategory('custom', isSystem: false);
        $before = $this->configVersion();

        Livewire::test(EditCookieCategory::class, ['record' => $custom->getRouteKey()])
            ->callAction('delete');

        $this->assertModelMissing($custom);
        $this->assertGreaterThan($before, $this->configVersion());
    }

    public function test_bulk_deleting_categories_asks_visitors_again(): void
    {
        $custom = $this->newCategory('custom', isSystem: false);
        $before = $this->configVersion();

        Livewire::test(ListCookieCategories::class)->callTableBulkAction('delete', [$custom]);

        $this->assertModelMissing($custom);
        $this->assertGreaterThan($before, $this->configVersion());
    }

    public function test_bulk_deleting_only_system_categories_keeps_the_version(): void
    {
        $system = $this->newCategory('system', isSystem: true);
        $before = $this->configVersion();

        Livewire::test(ListCookieCategories::class)->callTableBulkAction('delete', [$system]);

        $this->assertModelExists($system);
        $this->assertSame($before, $this->configVersion());
    }

    public function test_bulk_deleting_cookies_asks_visitors_again(): void
    {
        $category = $this->newCategory('custom', isSystem: false);
        $cookie = CookieModel::query()->create([
            'id' => (string) Str::uuid(),
            'category_id' => $category->id,
            'name' => 'test_cookie',
            'provider' => 'Provider',
            'purpose' => 'Purpose',
            'type' => 'first_party',
            'duration' => '1 year',
            'is_active' => true,
        ]);
        $before = $this->configVersion();

        Livewire::test(CookiesRelationManager::class, ['ownerRecord' => $category, 'pageClass' => EditCookieCategory::class])
            ->callTableBulkAction('delete', [$cookie]);

        $this->assertModelMissing($cookie);
        $this->assertGreaterThan($before, $this->configVersion());
    }

    public function test_bulk_deleting_scripts_asks_visitors_again(): void
    {
        $category = $this->newCategory('custom', isSystem: false);
        $script = CookieScriptModel::query()->create([
            'id' => (string) Str::uuid(),
            'category_id' => $category->id,
            'name' => 'Test script',
            'script_head' => '<script>1</script>',
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $before = $this->configVersion();

        Livewire::test(ScriptsRelationManager::class, ['ownerRecord' => $category, 'pageClass' => EditCookieCategory::class])
            ->callTableBulkAction('delete', [$script]);

        $this->assertModelMissing($script);
        $this->assertGreaterThan($before, $this->configVersion());
    }

    public function test_the_scripts_help_says_the_code_is_inserted_as_given(): void
    {
        // The middleware injects the stored code untouched, so the help must ask for the script tags
        $this->assertSame(
            'Pega el fragmento completo tal como lo da el proveedor, con sus etiquetas <script>. Se inserta sin modificar.',
            __('cookie-consent::cookie_consent.scripts.sections.scripts_description'),
        );
    }

    public function test_the_cookie_name_help_explains_the_wildcard(): void
    {
        // The banner deletes the cookies of a withdrawn category by these names
        $this->assertSame(
            'El nombre exacto de la cookie. Si cambia el final, termínalo en * (_ga_* vale para todas las que empiezan por _ga_).',
            __('cookie-consent::cookie_consent.cookies.fields.name_help'),
        );
    }

    public function test_bulk_delete_keeps_system_categories(): void
    {
        $system = $this->newCategory('system', isSystem: true);
        $custom = $this->newCategory('custom', isSystem: false);

        Livewire::test(ListCookieCategories::class)->callTableBulkAction('delete', [$system, $custom]);

        $this->assertModelExists($system);
        $this->assertModelMissing($custom);
    }

    public function test_category_relation_managers_render(): void
    {
        $category = $this->category();

        foreach ([CookiesRelationManager::class, ScriptsRelationManager::class] as $relationManager) {
            Livewire::test($relationManager, ['ownerRecord' => $category, 'pageClass' => EditCookieCategory::class])
                ->assertOk();
        }
    }

    public function test_the_cookies_of_a_category_come_by_name(): void
    {
        $category = $this->newCategory('custom', isSystem: false);
        $cookies = array_map(static fn (string $name): CookieModel => CookieModel::query()->create([
            'id' => (string) Str::uuid(),
            'category_id' => $category->id,
            'name' => $name,
            'provider' => 'Provider',
            'purpose' => 'Purpose',
            'type' => 'first_party',
            'duration' => '1 year',
            'is_active' => true,
        ]), ['zeta', 'alpha', 'mu']);

        Livewire::test(CookiesRelationManager::class, ['ownerRecord' => $category, 'pageClass' => EditCookieCategory::class])
            ->assertCanSeeTableRecords([$cookies[1], $cookies[2], $cookies[0]], inOrder: true);
    }

    public function test_consent_pages_render(): void
    {
        $consent = CookieConsentModel::create([
            'id' => (string) Str::uuid(),
            'visitor_id' => self::VISITOR_ID,
            'ip_hash' => hash('sha256', '127.0.0.1'),
            'user_agent' => 'PHPUnit',
            'preferences' => ['analytics' => true],
            'config_version' => 1,
            'consent_method' => 'banner',
            'consented_at' => now(),
            'expires_at' => now()->addYear(),
        ]);

        Livewire::test(ListCookieConsents::class)->assertOk()->assertCanSeeTableRecords([$consent]);
        Livewire::test(ViewCookieConsent::class, ['record' => $consent->getRouteKey()])
            ->assertOk()
            ->assertSee(self::VISITOR_ID);
    }

    public function test_table_labels_come_from_the_module_translations(): void
    {
        $translated = fn (string $key): bool => __($key) !== $key;
        $this->assertTrue($translated('cookie-consent::cookie_consent.consents.filters.authenticated'));
        $this->assertTrue($translated('cookie-consent::cookie_consent.consents.filters.consented_today'));
        $this->assertTrue($translated('cookie-consent::cookie_consent.categories.fields.created_at'));

        Livewire::test(ListCookieConsents::class)
            ->assertTableFilterExists('authenticated', fn (Filter $filter): bool => $filter->getLabel() === __('cookie-consent::cookie_consent.consents.filters.authenticated'))
            ->assertTableFilterExists('consented_today', fn (Filter $filter): bool => $filter->getLabel() === __('cookie-consent::cookie_consent.consents.filters.consented_today'));

        Livewire::test(ListCookieCategories::class)
            ->assertTableColumnExists('created_at', fn (TextColumn $column): bool => $column->getLabel() === __('cookie-consent::cookie_consent.categories.fields.created_at'));
    }

    public function test_consents_cannot_be_created_edited_or_deleted(): void
    {
        $consent = CookieConsentModel::create([
            'id' => (string) Str::uuid(),
            'visitor_id' => self::VISITOR_ID,
            'ip_hash' => hash('sha256', '127.0.0.1'),
            'user_agent' => 'PHPUnit',
            'preferences' => ['analytics' => true],
            'config_version' => 1,
            'consent_method' => 'banner',
            'consented_at' => now(),
            'expires_at' => now()->addYear(),
        ]);

        $this->assertFalse(CookieConsentResource::canCreate());
        $this->assertFalse(CookieConsentResource::canEdit($consent));
        $this->assertFalse(CookieConsentResource::canDelete($consent));
    }

    public function test_stats_widget_renders(): void
    {
        Livewire::test(ConsentStatsWidget::class)->assertOk();
    }

    public function test_the_stats_widget_is_registered_on_the_dashboard(): void
    {
        // The panel discovers module widgets the same way
        $provider = new CookieConsentServiceProvider($this->app);

        $this->assertContains(ConsentStatsWidget::class, $provider->registerFilamentWidgets());
        $this->assertTrue(ConsentStatsWidget::canView());
    }

    public function test_the_stats_widget_is_hidden_from_users_who_cannot_list_consents(): void
    {
        $this->actingAs(UserModel::factory()->create());

        $this->assertFalse(ConsentStatsWidget::canView());
    }

    public function test_the_settings_page_shows_the_default_of_now_for_an_earlier_factory_text(): void
    {
        $earlier = 'Usamos cookies propias y de terceros para mejorar tu experiencia y mostrar contenido personalizado.';
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('cookie-consent.banner_description', $earlier);

        $shown = Livewire::test(CookieConsentSettings::class)->get('data.banner_description');

        $this->assertSame('Este sitio usa las cookies necesarias para funcionar. Si hay otras, solo se guardan si las aceptas.', $shown);
        // Opening the page stores nothing
        $this->assertSame($earlier, $settings->getStored('cookie-consent.banner_description'));
    }

    public function test_the_banner_settings_page_has_no_logo_or_page_blocking_options(): void
    {
        Livewire::test(CookieConsentSettings::class)
            ->assertOk()
            ->assertFormFieldDoesNotExist('show_logo')
            ->assertFormFieldDoesNotExist('block_page_until_consent');
    }

    public function test_stored_logo_and_page_blocking_settings_from_older_versions_are_ignored(): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('cookie-consent.show_logo', '1');
        $settings->set('cookie-consent.block_page_until_consent', '1');

        Livewire::test(CookieConsentSettings::class)
            ->assertOk()
            ->call('save')
            ->assertHasNoFormErrors();

        $config = app(BannerConfigServiceInterface::class)->getBannerConfig()->toArray();
        $this->assertArrayNotHasKey('showLogo', $config);
        $this->assertArrayNotHasKey('blockPageUntilConsent', $config);
    }

    public function test_custom_banner_theme_shows_the_colour_pickers(): void
    {
        Livewire::test(CookieConsentSettings::class)
            ->assertOk()
            ->fillForm(['banner_theme' => 'custom'])
            ->assertFormFieldIsVisible('primary_color');
    }

    /**
     * cookie-consent#107
     */
    #[DataProvider('notColours')]
    public function test_the_custom_theme_takes_only_hexadecimal_colours(?string $value, string $rule): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('cookie-consent.banner_title', 'Cookies');

        foreach (['primary_color', 'secondary_color', 'background_color', 'text_color'] as $field) {
            $stored = $settings->get('cookie-consent.'.$field);

            Livewire::test(CookieConsentSettings::class)
                ->fillForm(['banner_theme' => 'custom', 'banner_title' => 'Otro', $field => $value])
                ->call('save')
                ->assertHasFormErrors([$field => $rule]);

            $this->assertSame($stored, $settings->get('cookie-consent.'.$field));
        }

        $this->assertSame('Cookies', $settings->get('cookie-consent.banner_title'));
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function notColours(): iterable
    {
        yield 'no colour' => ['abc!', HexColourFormat::class];
        yield 'a name' => ['teal', HexColourFormat::class];
        yield 'with transparency' => ['#12345678', HexColourFormat::class];
        yield 'empty' => ['', 'required'];
        yield 'none' => [null, 'required'];
    }

    public function test_the_colours_are_stored_alike_however_they_are_written(): void
    {
        Livewire::test(CookieConsentSettings::class)
            ->fillForm(['banner_theme' => 'custom', 'primary_color' => '#4c1', 'text_color' => 'ffffff'])
            ->call('save')
            ->assertHasNoFormErrors();

        $colors = app(BannerConfigServiceInterface::class)->getBannerConfig()->colors;
        $this->assertSame('#44CC11', $colors['primary']);
        $this->assertSame('#FFFFFF', $colors['text']);
    }

    public function test_the_other_themes_ask_for_no_colour_and_keep_the_stored_ones(): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('cookie-consent.primary_color', '#123456');

        Livewire::test(CookieConsentSettings::class)
            ->fillForm(['banner_theme' => 'custom', 'primary_color' => 'abc!', 'text_color' => ''])
            ->fillForm(['banner_theme' => 'dark'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('#123456', $settings->get('cookie-consent.primary_color'));
    }

    public function test_the_privacy_policy_url_can_be_a_path_of_the_site(): void
    {
        Livewire::test(CookieConsentSettings::class)
            ->assertDontSeeHtml('type="url"')
            ->fillForm(['privacy_policy_url' => '/politica-de-privacidad'])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    #[DataProvider('notAPathOrAWebAddress')]
    public function test_the_privacy_policy_url_must_be_a_path_or_a_web_address(string $url): void
    {
        Livewire::test(CookieConsentSettings::class)
            ->fillForm(['privacy_policy_url' => $url])
            ->call('save')
            ->assertHasFormErrors(['privacy_policy_url']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notAPathOrAWebAddress(): array
    {
        return [
            'script' => ['javascript:alert(1)'],
            // Browsers read "/\host" as "//host": another site
            'backslash after the slash' => ['/\\evil.example'],
        ];
    }

    public function test_the_floating_button_can_be_turned_off(): void
    {
        Livewire::test(CookieConsentSettings::class)
            ->assertFormSet(['show_floating_button' => true])
            ->fillForm(['show_floating_button' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(app(BannerConfigServiceInterface::class)->getBannerConfig()->showFloatingButton);
    }

    public function test_the_container_category_offers_only_optional_categories(): void
    {
        $component = Livewire::test(CookieConsentSettings::class)
            ->fillForm(['gtm_enabled' => true])
            ->assertFormFieldIsVisible('gtm_category');

        $component->assertFormFieldExists('gtm_category', function (Select $field): bool {
            $options = array_keys($field->getOptions());

            return in_array('analytics', $options, true)
                && in_array('marketing', $options, true)
                && ! in_array('necessary', $options, true);
        });
    }

    public function test_the_container_category_is_saved(): void
    {
        Livewire::test(CookieConsentSettings::class)
            ->fillForm(['gtm_enabled' => true, 'gtm_container_id' => 'GTM-ABC123', 'gtm_category' => 'marketing'])
            ->call('save')
            ->assertHasNoFormErrors();

        $config = app(BannerConfigServiceInterface::class)->getBannerConfig();
        $this->assertSame('marketing', $config->gtmCategory);
        $this->assertSame('GTM-ABC123', $config->gtmContainerId);
    }

    public function test_a_required_category_cannot_hold_the_container(): void
    {
        Livewire::test(CookieConsentSettings::class)
            ->fillForm(['gtm_enabled' => true, 'gtm_container_id' => 'GTM-ABC123', 'gtm_category' => 'necessary'])
            ->call('save')
            ->assertHasFormErrors(['gtm_category']);
    }

    #[DataProvider('notAContainerId')]
    public function test_the_container_id_must_look_like_one(string $containerId): void
    {
        Livewire::test(CookieConsentSettings::class)
            ->fillForm(['gtm_enabled' => true, 'gtm_container_id' => $containerId, 'gtm_category' => 'analytics'])
            ->call('save')
            ->assertHasFormErrors(['gtm_container_id']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notAContainerId(): array
    {
        return [
            'script injection' => ["GTM-ABC');alert(1);//"],
            'another tag id' => ['G-ABC123'],
            'lower case' => ['gtm-abc123'],
            'trailing newline' => ["GTM-ABC123\n"],
        ];
    }

    public function test_saved_settings_reach_the_banner_without_touching_the_module_files(): void
    {
        $settingsFile = dirname(__DIR__, 3).'/config/settings.php';
        $checksum = md5_file($settingsFile);
        $settings = app(SettingsServiceInterface::class);
        $settings->set('cookie-consent.privacy_policy_url', 'https://old.example/privacy');
        $settings->set('cookie-consent.show_reject_all', '1');
        $settings->set('cookie-consent.config_version', '7');
        // Its link is only drawn while the page is published
        $settings->set('legal_privacy_content', '<p>Política</p>');
        $settings->set('legal_privacy_published', '1');

        Livewire::test(CookieConsentSettings::class)
            ->fillForm([
                'privacy_policy_url' => '/politica-de-privacidad',
                'banner_theme' => 'custom',
                'primary_color' => '#123456',
                'show_reject_all' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $config = app(BannerConfigServiceInterface::class)->getBannerConfig();
        $this->assertSame('/politica-de-privacidad', $config->texts['privacyUrl']);
        $this->assertSame('custom', $config->theme);
        $this->assertSame('#123456', $config->colors['primary']);
        $this->assertFalse($config->showRejectAll);
        $this->assertSame('0', $settings->get('cookie-consent.show_reject_all'));
        $this->assertSame('7', $settings->get('cookie-consent.config_version'));
        $this->assertSame($checksum, md5_file($settingsFile));
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, mixed>}>
     */
    public static function settingsThatChangeTheCategoriesShown(): iterable
    {
        yield 'turning the container on' => [
            ['gtm_enabled' => '0', 'consent_mode_enabled' => '0'],
            ['gtm_enabled' => true, 'gtm_container_id' => 'GTM-TEST123', 'gtm_category' => 'analytics'],
        ];
        yield 'moving the container to another category' => [
            ['gtm_enabled' => '1', 'gtm_container_id' => 'GTM-OLD0001', 'gtm_category' => 'analytics', 'consent_mode_enabled' => '0'],
            ['gtm_category' => 'marketing'],
        ];
        yield 'turning Consent Mode off while the container reads it' => [
            ['gtm_enabled' => '1', 'gtm_container_id' => 'GTM-OLD0001', 'gtm_category' => 'analytics', 'consent_mode_enabled' => '1'],
            ['consent_mode_enabled' => false],
        ];
    }

    /**
     * The banner then offers other categories, so visitors are asked again.
     *
     * @param  array<string, string>  $stored
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('settingsThatChangeTheCategoriesShown')]
    public function test_settings_that_change_the_categories_shown_ask_visitors_again(array $stored, array $changes): void
    {
        $this->withoutCookiesOrScripts($stored);
        $before = $this->configVersion();

        Livewire::test(CookieConsentSettings::class)
            ->fillForm($changes)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($before + 1, $this->configVersion());
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, mixed>}>
     */
    public static function settingsThatKeepTheCategoriesShown(): iterable
    {
        yield 'a banner text' => [
            ['gtm_enabled' => '1', 'gtm_container_id' => 'GTM-OLD0001', 'gtm_category' => 'analytics', 'consent_mode_enabled' => '0'],
            ['banner_title' => 'Cookies en la guarida'],
        ];
        // With Consent Mode the container reads every category's signal: all are offered already
        yield 'moving the container while Consent Mode is on' => [
            ['gtm_enabled' => '1', 'gtm_container_id' => 'GTM-OLD0001', 'gtm_category' => 'analytics', 'consent_mode_enabled' => '1'],
            ['gtm_category' => 'marketing'],
        ];
    }

    /**
     * @param  array<string, string>  $stored
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('settingsThatKeepTheCategoriesShown')]
    public function test_settings_that_keep_the_categories_shown_keep_the_version(array $stored, array $changes): void
    {
        $this->withoutCookiesOrScripts($stored);
        $before = $this->configVersion();

        Livewire::test(CookieConsentSettings::class)
            ->fillForm($changes)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($before, $this->configVersion());
    }

    public function test_the_category_list_marks_the_categories_visitors_do_not_see(): void
    {
        $this->withoutCookiesOrScripts(['gtm_enabled' => '0']);
        $necessary = CookieCategoryModel::query()->where('slug', 'necessary')->firstOrFail();
        $marketing = CookieCategoryModel::query()->where('slug', 'marketing')->firstOrFail();
        $unused = __('cookie-consent::cookie_consent.categories.unused');

        /** @var Testable<ListCookieCategories> $list */
        $list = Livewire::test(ListCookieCategories::class);

        $column = $list->instance()->getTable()->getColumn('name');
        $this->assertInstanceOf(TextColumn::class, $column);
        $this->assertSame($unused, $column->record($marketing)->getDescriptionBelow());
        $this->assertNull($column->record($necessary)->getDescriptionBelow());
        $list->assertSee($unused);
    }

    public function test_the_settings_page_shows_the_stored_settings_or_the_module_defaults(): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('cookie-consent.banner_title', 'Cookies en la guarida');
        $settings->set('cookie-consent.show_reject_all', '0');
        SettingModel::query()->where('key', 'cookie-consent.primary_color')->delete();
        $settings->clearCache();

        Livewire::test(CookieConsentSettings::class)
            ->assertOk()
            ->assertFormSet([
                'banner_title' => 'Cookies en la guarida',
                'show_reject_all' => false,
                'primary_color' => '#10B981',
            ]);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function bannerTextDefaults(): iterable
    {
        yield 'Spanish' => ['es', [
            'banner_title' => 'Utilizamos cookies',
            'accept_all_text' => 'Aceptar todas',
            'privacy_policy_link_text' => 'Política de privacidad',
        ]];
        yield 'English' => ['en', [
            'banner_title' => 'We use cookies',
            'accept_all_text' => 'Accept all',
            'privacy_policy_link_text' => 'Privacy policy',
        ]];
    }

    /**
     * @param  array<string, string>  $expected
     */
    #[DataProvider('bannerTextDefaults')]
    public function test_the_settings_page_shows_the_banner_texts_in_the_language_of_the_site_when_none_is_stored(string $locale, array $expected): void
    {
        app()->setLocale($locale);
        SettingModel::query()->where('key', 'like', 'cookie-consent.%')->delete();
        app(SettingsServiceInterface::class)->clearCache();

        Livewire::test(CookieConsentSettings::class)->assertFormSet($expected);
    }

    public function test_the_generic_module_settings_page_no_longer_edits_the_banner(): void
    {
        $bannerSettings = fn (): array => SettingModel::query()
            ->where('key', 'like', 'cookie-consent.%')
            ->orderBy('key')
            ->pluck('value', 'key')
            ->all();
        $before = $bannerSettings();

        $response = $this->get(ModuleSettingsPage::getUrl(['module' => 'cookie-consent']));

        // Core 3.0.1 shows the page without a form; newer cores send a module without a schema back to the module list
        if ($response->isRedirect()) {
            $response->assertRedirect(ModulesPage::getUrl());
        } else {
            $response->assertOk()
                ->assertSee(__('modules.filament.settings_page.no_settings'))
                ->assertDontSee('wire:submit="save"', false);
        }

        $this->assertSame($before, $bannerSettings());
    }

    private function newCategory(string $slug, bool $isSystem): CookieCategoryModel
    {
        return CookieCategoryModel::create([
            'id' => (string) Str::uuid(),
            'name' => "Category {$slug}",
            'slug' => "test-{$slug}",
            'description' => 'Test category',
            'is_required' => false,
            'is_system' => $isSystem,
            'sort_order' => 100,
        ]);
    }

    /**
     * Categories with nothing behind them but what the given settings add.
     *
     * @param  array<string, string>  $settings
     */
    private function withoutCookiesOrScripts(array $settings): void
    {
        CookieModel::query()->delete();
        CookieScriptModel::query()->delete();
        foreach ($settings as $key => $value) {
            app(SettingsServiceInterface::class)->set("cookie-consent.{$key}", $value);
        }
    }

    private function configVersion(): int
    {
        return $this->app->make(ConsentServiceInterface::class)->getConfigVersion();
    }

    private function category(): CookieCategoryModel
    {
        return CookieCategoryModel::query()->orderBy('sort_order')->firstOrFail();
    }
}
