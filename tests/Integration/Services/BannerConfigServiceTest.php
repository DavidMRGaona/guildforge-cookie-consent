<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Integration\Services;

use App\Application\Services\SettingsServiceInterface;
use Modules\CookieConsent\Application\Services\BannerConfigServiceInterface;
use Modules\CookieConsent\Application\Services\ConsentServiceInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The settings modal takes every label from the banner texts, so none of them is
 * written by hand in the template.
 */
final class BannerConfigServiceTest extends ModuleTestCase
{
    protected ?string $moduleName = 'cookie-consent';

    protected bool $autoEnableModule = true;

    public function test_texts_carry_the_settings_modal_labels(): void
    {
        $texts = $this->app->make(BannerConfigServiceInterface::class)->getBannerConfig()->texts;

        $this->assertSame([
            'required' => 'Obligatoria',
            'showCookies' => 'Ver cookies',
            'cookieColumn' => 'Cookie',
            'providerColumn' => 'Proveedor',
            'durationColumn' => 'Duración',
            'cancel' => 'Cancelar',
            'close' => 'Cerrar',
        ], array_intersect_key($texts, array_flip([
            'required',
            'showCookies',
            'cookieColumn',
            'providerColumn',
            'durationColumn',
            'cancel',
            'close',
        ])));
    }

    public function test_the_theme_follows_the_site_mode_when_none_was_chosen(): void
    {
        $this->assertSame('auto', $this->app->make(BannerConfigServiceInterface::class)->getBannerConfig()->theme);
    }

    public function test_texts_carry_the_message_for_a_choice_that_was_not_saved(): void
    {
        $texts = $this->app->make(BannerConfigServiceInterface::class)->getBannerConfig()->texts;

        $this->assertSame(
            'No hemos podido guardar tu elección. Vuelve a intentarlo y, si sigue fallando, recarga la página.',
            $texts['saveError'],
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function earlierFactoryTexts(): array
    {
        return [
            'the one the first seeder stored' => ['Usamos cookies propias y de terceros para mejorar tu experiencia, analizar el tráfico y mostrarte contenido personalizado. Puedes aceptar todas las cookies, rechazarlas o configurar tus preferencias.'],
            'the default in Spanish' => ['Usamos cookies propias y de terceros para mejorar tu experiencia y mostrar contenido personalizado.'],
            'the default in English' => ['We use our own and third-party cookies to improve your experience and show personalized content.'],
        ];
    }

    #[DataProvider('earlierFactoryTexts')]
    public function test_an_earlier_factory_text_stored_gives_way_without_touching_anything(string $earlier): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('cookie-consent.banner_description', $earlier);
        $consent = $this->app->make(ConsentServiceInterface::class);
        $version = $consent->getConfigVersion();

        $config = $this->app->make(BannerConfigServiceInterface::class)->getBannerConfig();

        $this->assertSame('Este sitio usa las cookies necesarias para funcionar. Si hay otras, solo se guardan si las aceptas.', $config->texts['description']);
        $this->assertSame($earlier, $settings->getStored('cookie-consent.banner_description'));
        // Visitors are not asked again
        $this->assertSame($version, $consent->getConfigVersion());
        $this->assertSame($version, $config->configVersion);
    }

    public function test_a_text_of_the_site_is_kept_even_when_it_looks_like_a_factory_one(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);

        foreach (['Usamos galletas de chocolate.', 'Usamos cookies propias y de terceros para mejorar tu experiencia y mostrar contenido personalizado. Escríbenos.', ''] as $own) {
            $settings->set('cookie-consent.banner_description', $own);

            $this->assertSame($own, $this->app->make(BannerConfigServiceInterface::class)->getBannerConfig()->texts['description']);
        }
    }
}
