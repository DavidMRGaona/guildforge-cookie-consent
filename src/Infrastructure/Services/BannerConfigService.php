<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Infrastructure\Services;

use App\Application\Services\SettingsServiceInterface;
use Modules\CookieConsent\Application\DTOs\BannerConfigDTO;
use Modules\CookieConsent\Application\Services\BannerConfigServiceInterface;
use Modules\CookieConsent\Application\Services\ConsentModeServiceInterface;
use Modules\CookieConsent\Application\Services\ConsentServiceInterface;

final readonly class BannerConfigService implements BannerConfigServiceInterface
{
    public function __construct(
        private SettingsServiceInterface $settingsService,
        private ConsentServiceInterface $consentService,
        private ConsentModeServiceInterface $consentModeService,
    ) {}

    public function getBannerConfig(): BannerConfigDTO
    {
        return new BannerConfigDTO(
            position: $this->settingsService->get('cookie-consent.banner_position', 'bottom'),
            layout: $this->settingsService->get('cookie-consent.banner_layout', 'bar'),
            theme: $this->settingsService->get('cookie-consent.banner_theme', 'auto'),
            colors: [
                'primary' => $this->settingsService->get('cookie-consent.primary_color', '#10B981'),
                'secondary' => $this->settingsService->get('cookie-consent.secondary_color', '#6B7280'),
                'background' => $this->settingsService->get('cookie-consent.background_color', '#FFFFFF'),
                'text' => $this->settingsService->get('cookie-consent.text_color', '#1F2937'),
            ],
            showRejectAll: (bool) $this->settingsService->get('cookie-consent.show_reject_all', true),
            showSettingsButton: (bool) $this->settingsService->get('cookie-consent.show_settings_button', true),
            validityDays: (int) $this->settingsService->get('cookie-consent.consent_validity_days', 365),
            reconsentOnChange: (bool) $this->settingsService->get('cookie-consent.reconsent_on_change', true),
            configVersion: $this->consentService->getConfigVersion(),
            texts: [
                'title' => $this->settingsService->get('cookie-consent.banner_title', __('cookie-consent::cookie_consent.frontend.default_title')),
                'description' => BannerTextDefaults::shown(
                    'banner_description',
                    $this->settingsService->get('cookie-consent.banner_description', __('cookie-consent::cookie_consent.frontend.default_description')),
                ),
                'acceptAll' => $this->settingsService->get('cookie-consent.accept_all_text', __('cookie-consent::cookie_consent.frontend.accept_all')),
                'rejectAll' => $this->settingsService->get('cookie-consent.reject_all_text', __('cookie-consent::cookie_consent.frontend.reject_all')),
                'settings' => $this->settingsService->get('cookie-consent.settings_text', __('cookie-consent::cookie_consent.frontend.settings')),
                'save' => $this->settingsService->get('cookie-consent.save_settings_text', __('cookie-consent::cookie_consent.frontend.save_preferences')),
                'privacyLink' => $this->settingsService->get('cookie-consent.privacy_policy_link_text', __('cookie-consent::cookie_consent.frontend.privacy_policy')),
                'privacyUrl' => $this->settingsService->get('cookie-consent.privacy_policy_url', '/politica-de-privacidad'),
                'required' => __('cookie-consent::cookie_consent.frontend.required_category'),
                'showCookies' => __('cookie-consent::cookie_consent.frontend.show_cookies'),
                'cookieColumn' => __('cookie-consent::cookie_consent.frontend.cookie_column'),
                'providerColumn' => __('cookie-consent::cookie_consent.frontend.provider_column'),
                'durationColumn' => __('cookie-consent::cookie_consent.frontend.duration_column'),
                'cancel' => __('cookie-consent::cookie_consent.frontend.cancel'),
                'close' => __('cookie-consent::cookie_consent.frontend.close'),
                'preferences' => __('cookie-consent::cookie_consent.frontend.preferences'),
                'saveError' => __('cookie-consent::cookie_consent.frontend.save_error'),
            ],
            gtmEnabled: (bool) $this->settingsService->get('cookie-consent.gtm_enabled', false),
            gtmContainerId: $this->settingsService->get('cookie-consent.gtm_container_id', ''),
            consentModeEnabled: (bool) $this->settingsService->get('cookie-consent.consent_mode_enabled', true),
            gtmCategory: (string) $this->settingsService->get('cookie-consent.gtm_category', 'analytics'),
            showFloatingButton: (bool) $this->settingsService->get('cookie-consent.show_floating_button', true),
            preferencesUrl: route('cookie-consent.preferences', absolute: false),
            consentModeDefaults: $this->consentModeService->defaults(),
        );
    }

    public function getConsentValidityDays(): int
    {
        return (int) $this->settingsService->get('cookie-consent.consent_validity_days', 365);
    }
}
