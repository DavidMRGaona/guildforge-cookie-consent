<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Filament\Pages;

use App\Application\Services\SettingsServiceInterface;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Concerns\SafeModuleNavigation;
use App\Filament\Support\HexColours;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Modules\CookieConsent\Application\DTOs\CategoryDTO;
use Modules\CookieConsent\Application\Services\VisibleCategoriesServiceInterface;
use Modules\CookieConsent\Domain\Enums\BannerLayout;
use Modules\CookieConsent\Domain\Enums\BannerPosition;
use Modules\CookieConsent\Domain\Enums\BannerTheme;
use Modules\CookieConsent\Domain\Events\CookieConfigurationChanged;
use Modules\CookieConsent\Domain\Repositories\CookieCategoryRepositoryInterface;
use Modules\CookieConsent\Domain\ValueObjects\GtmContainerId;
use Modules\CookieConsent\Infrastructure\Services\BannerTextDefaults;

/**
 * Banner settings, stored as "cookie-consent.<key>" settings: the same place
 * BannerConfigService reads them from.
 *
 * @property Schema $form
 */
final class CookieConsentSettings extends Page implements HasForms
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;
    use SafeModuleNavigation;

    private const string PREFIX = 'cookie-consent.';

    /**
     * Settings edited on this page; any other "cookie-consent.*" setting
     * (config_version) is left as it is.
     *
     * @var list<string>
     */
    private const array KEYS = [
        'banner_position',
        'banner_layout',
        'banner_theme',
        'primary_color',
        'secondary_color',
        'background_color',
        'text_color',
        'banner_title',
        'banner_description',
        'accept_all_text',
        'reject_all_text',
        'settings_text',
        'save_settings_text',
        'privacy_policy_link_text',
        'privacy_policy_url',
        'show_reject_all',
        'show_settings_button',
        'show_floating_button',
        'consent_validity_days',
        'reconsent_on_change',
        'gtm_enabled',
        'gtm_container_id',
        'gtm_category',
        'consent_mode_enabled',
    ];

    /** @var list<string> */
    private const array BOOLEAN_KEYS = [
        'show_reject_all',
        'show_settings_button',
        'show_floating_button',
        'reconsent_on_change',
        'gtm_enabled',
        'consent_mode_enabled',
    ];

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 110;

    protected string $view = 'filament.pages.simple-settings';

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('cookie-consent::cookie_consent.settings.navigation');
    }

    public function getTitle(): string
    {
        return __('cookie-consent::cookie_consent.settings.title');
    }

    public static function canAccess(): bool
    {
        return self::userCan('settings.manage');
    }

    public function mount(SettingsServiceInterface $settings): void
    {
        // A setting never stored shows the default: the banner texts in the language of the site,
        // the rest from the module's config/settings.php
        /** @var array<string, mixed> $defaults */
        $defaults = config('modules.settings.cookie-consent', []);
        $state = [];

        foreach (self::KEYS as $key) {
            $value = BannerTextDefaults::shown($key, $settings->get(self::PREFIX.$key, BannerTextDefaults::for($key) ?? $defaults[$key] ?? null));

            $state[$key] = in_array($key, self::BOOLEAN_KEYS, true)
                ? filter_var($value, FILTER_VALIDATE_BOOLEAN)
                : $value;
        }

        $this->form->fill($state);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components(self::getFormSchemaComponents())
            ->statePath('data');
    }

    public function save(SettingsServiceInterface $settings, VisibleCategoriesServiceInterface $visibleCategories): void
    {
        // The container and Consent Mode decide which categories the banner offers
        $categoriesShownBefore = $this->categoriesShown($visibleCategories);

        // Hidden fields (custom colours, GTM container) are not in the state: their
        // stored values stay
        foreach ($this->form->getState() as $key => $value) {
            if (! in_array($key, self::KEYS, true)) {
                continue;
            }

            $settings->set(self::PREFIX.$key, match (true) {
                is_bool($value) => $value ? '1' : '0',
                $value instanceof BackedEnum => (string) $value->value,
                is_scalar($value) => (string) $value,
                default => '',
            });
        }

        // The banner now offers other categories: visitors are asked again
        if ($this->categoriesShown($visibleCategories) !== $categoriesShownBefore) {
            event(new CookieConfigurationChanged(
                changeType: 'updated',
                entityType: 'settings',
                entityId: 'categories_shown',
            ));
        }

        Notification::make()
            ->title(__('cookie-consent::cookie_consent.settings.saved'))
            ->success()
            ->send();
    }

    /**
     * @return list<string>
     */
    private function categoriesShown(VisibleCategoriesServiceInterface $visibleCategories): array
    {
        return array_map(
            fn (CategoryDTO $category): string => $category->slug,
            $visibleCategories->getVisibleCategories(),
        );
    }

    /**
     * @return array<Component>
     */
    public static function getFormSchemaComponents(): array
    {
        return [
            Section::make(__('cookie-consent::cookie_consent.settings.appearance'))
                ->schema([
                    Select::make('banner_position')
                        ->label(__('cookie-consent::cookie_consent.settings.banner_position'))
                        ->options(BannerPosition::class)
                        ->native(false)
                        ->default('bottom'),

                    Select::make('banner_layout')
                        ->label(__('cookie-consent::cookie_consent.settings.banner_layout'))
                        ->options(BannerLayout::class)
                        ->native(false)
                        ->default('bar'),

                    Select::make('banner_theme')
                        ->label(__('cookie-consent::cookie_consent.settings.banner_theme'))
                        ->options(BannerTheme::class)
                        ->native(false)
                        ->default('auto')
                        ->live(),

                    Grid::make(2)
                        ->schema([
                            ColorPicker::make('primary_color')
                                ->label(__('cookie-consent::cookie_consent.settings.primary_color'))
                                ->tap(HexColours::only(...))
                                ->required()
                                ->default('#10B981'),

                            ColorPicker::make('secondary_color')
                                ->label(__('cookie-consent::cookie_consent.settings.secondary_color'))
                                ->tap(HexColours::only(...))
                                ->required()
                                ->default('#6B7280'),

                            ColorPicker::make('background_color')
                                ->label(__('cookie-consent::cookie_consent.settings.background_color'))
                                ->tap(HexColours::only(...))
                                ->required()
                                ->default('#FFFFFF'),

                            ColorPicker::make('text_color')
                                ->label(__('cookie-consent::cookie_consent.settings.text_color'))
                                ->tap(HexColours::only(...))
                                ->required()
                                ->default('#1F2937'),
                        ])
                        ->visible(fn (Get $get): bool => $get('banner_theme') === BannerTheme::Custom),
                ])
                ->columns(2),

            Section::make(__('cookie-consent::cookie_consent.settings.texts'))
                ->description(__('cookie-consent::cookie_consent.settings.texts_description'))
                ->schema([
                    TextInput::make('banner_title')
                        ->label(__('cookie-consent::cookie_consent.settings.banner_title')),

                    Textarea::make('banner_description')
                        ->label(__('cookie-consent::cookie_consent.settings.banner_description'))
                        ->rows(3)
                        ->columnSpanFull(),

                    Grid::make(2)
                        ->schema([
                            TextInput::make('accept_all_text')
                                ->label(__('cookie-consent::cookie_consent.settings.accept_all_text')),

                            TextInput::make('reject_all_text')
                                ->label(__('cookie-consent::cookie_consent.settings.reject_all_text')),

                            TextInput::make('settings_text')
                                ->label(__('cookie-consent::cookie_consent.settings.settings_text')),

                            TextInput::make('save_settings_text')
                                ->label(__('cookie-consent::cookie_consent.settings.save_settings_text')),
                        ]),

                    TextInput::make('privacy_policy_link_text')
                        ->label(__('cookie-consent::cookie_consent.settings.privacy_policy_link_text')),

                    TextInput::make('privacy_policy_url')
                        ->label(__('cookie-consent::cookie_consent.settings.privacy_policy_url'))
                        ->helperText(__('cookie-consent::cookie_consent.settings.privacy_policy_url_help'))
                        ->placeholder('/politica-de-privacidad')
                        // A page of this site ("/politica-de-privacidad") or a web address: the
                        // default is relative, so ->url() blocked the whole form
                        ->rules([
                            fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (! is_string($value) || $value === '') {
                                    return;
                                }

                                // Not "//host" nor "/\host", which browsers also read as another site
                                $isSitePath = str_starts_with($value, '/') && ! in_array(substr($value, 1, 1), ['/', '\\'], true);
                                $isWebAddress = filter_var($value, FILTER_VALIDATE_URL) !== false
                                    && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true);

                                if (! $isSitePath && ! $isWebAddress) {
                                    $fail(__('cookie-consent::cookie_consent.settings.privacy_policy_url_invalid'));
                                }
                            },
                        ]),
                ])
                ->columns(2),

            Section::make(__('cookie-consent::cookie_consent.settings.behavior'))
                ->schema([
                    Toggle::make('show_reject_all')
                        ->label(__('cookie-consent::cookie_consent.settings.show_reject_all'))
                        ->default(true),

                    Toggle::make('show_settings_button')
                        ->label(__('cookie-consent::cookie_consent.settings.show_settings_button'))
                        ->default(true),

                    Toggle::make('show_floating_button')
                        ->label(__('cookie-consent::cookie_consent.settings.show_floating_button'))
                        ->helperText(__('cookie-consent::cookie_consent.settings.show_floating_button_help'))
                        ->default(true),

                    TextInput::make('consent_validity_days')
                        ->label(__('cookie-consent::cookie_consent.settings.consent_validity_days'))
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(365)
                        ->default(365)
                        ->helperText(__('cookie-consent::cookie_consent.settings.consent_validity_days_help')),

                    Toggle::make('reconsent_on_change')
                        ->label(__('cookie-consent::cookie_consent.settings.reconsent_on_change'))
                        ->helperText(__('cookie-consent::cookie_consent.settings.reconsent_on_change_help'))
                        ->default(true),
                ])
                ->columns(2),

            Section::make(__('cookie-consent::cookie_consent.settings.integrations'))
                ->schema([
                    Toggle::make('gtm_enabled')
                        ->label(__('cookie-consent::cookie_consent.settings.gtm_enabled'))
                        ->live(),

                    TextInput::make('gtm_container_id')
                        ->label(__('cookie-consent::cookie_consent.settings.gtm_container_id'))
                        ->placeholder('GTM-XXXXXX')
                        // Written into the page's JavaScript as it is
                        ->regex(GtmContainerId::PATTERN)
                        ->validationMessages(['regex' => __('cookie-consent::cookie_consent.settings.gtm_container_id_invalid')])
                        ->required(fn (Get $get): bool => (bool) $get('gtm_enabled'))
                        ->visible(fn (Get $get): bool => (bool) $get('gtm_enabled')),

                    Select::make('gtm_category')
                        ->label(__('cookie-consent::cookie_consent.settings.gtm_category'))
                        ->helperText(__('cookie-consent::cookie_consent.settings.gtm_category_help'))
                        // A required category counts as accepted, so it would not hold the container back
                        ->options(fn (): array => self::optionalCategoryOptions())
                        ->native(false)
                        ->default('analytics')
                        ->required(fn (Get $get): bool => (bool) $get('gtm_enabled'))
                        ->visible(fn (Get $get): bool => (bool) $get('gtm_enabled')),

                    Toggle::make('consent_mode_enabled')
                        ->label(__('cookie-consent::cookie_consent.settings.consent_mode_enabled'))
                        ->helperText(__('cookie-consent::cookie_consent.settings.consent_mode_enabled_help'))
                        ->default(true),
                ])
                ->columns(2),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function optionalCategoryOptions(): array
    {
        $options = [];

        foreach (app(CookieCategoryRepositoryInterface::class)->findAll() as $category) {
            if (! $category->isRequired()) {
                $options[$category->slug()] = $category->name();
            }
        }

        return $options;
    }

    protected function getHeaderActions(): array
    {
        return array_filter([
            $this->knowledgeGuideAction('cookie-consent.panel.banner-settings'),
        ]);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label(__('common.save'))
                ->submit('save'),
        ];
    }
}
