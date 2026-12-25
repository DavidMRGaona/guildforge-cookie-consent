<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Infrastructure\Cookies;

use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Application\Cookies\Services\CookieDeclarationRegistryInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Domain\Cookies\Enums\CookieType;
use Modules\CookieConsent\Application\Services\BannerConfigServiceInterface;
use Modules\CookieConsent\Application\Services\ConsentServiceInterface;
use Modules\CookieConsent\Domain\ValueObjects\GtmContainerId;
use Modules\CookieConsent\Http\Middleware\InjectCookieScripts;

/**
 * The cookies this module answers for in the core's registry (cookie-consent#123): the one that keeps the
 * visitor's choice, and the ones the administrators wrote down in the panel (the necessary ones, and those
 * of the categories with scripts the module injects). The cookie policy of the core lists what the registry
 * holds, so the policy and the banner say the same.
 */
final readonly class ModuleCookies
{
    public const string NECESSARY = 'necessary';

    public function __construct(
        private ConsentServiceInterface $consent,
        private BannerConfigServiceInterface $banner,
        private SiteBrandingServiceInterface $branding,
    ) {}

    public function declareIn(CookieDeclarationRegistryInterface $registry): void
    {
        $registry->declare(new DeclaredCookieDTO(
            name: InjectCookieScripts::CONSENT_COOKIE_NAME,
            categorySlug: self::NECESSARY,
            // The association's name from the site settings, APP_NAME when it is blank
            provider: $this->branding->siteName(),
            purpose: (string) __('cookie-consent::cookie_consent.declared.choice_purpose'),
            // setCookieConsent() in consent-manager.ts
            duration: (string) __('cookie-consent::cookie_consent.declared.choice_duration'),
        ));

        $containerLoads = $this->banner->getBannerConfig()->gtmContainer() instanceof GtmContainerId;
        $declared = array_column($registry->all(), 'name');

        foreach ($this->consent->getCategories() as $category) {
            // The necessary ones are always set. In the others nothing here sets a cookie without a script:
            // those another module sets are declared by that module, only while it is running
            if (! $category->isRequired && ! $containerLoads && ! $category->hasScripts) {
                continue;
            }

            foreach ($category->cookies as $cookie) {
                // Whoever sets a cookie says what it is for: a copy kept in the panel never replaces it
                if (in_array($cookie->name, $declared, true)) {
                    continue;
                }

                $registry->declare(new DeclaredCookieDTO(
                    name: $cookie->name,
                    categorySlug: $category->slug,
                    provider: $cookie->provider,
                    purpose: $cookie->purpose,
                    duration: $cookie->duration,
                    type: CookieType::from($cookie->type),
                ));
            }
        }
    }
}
