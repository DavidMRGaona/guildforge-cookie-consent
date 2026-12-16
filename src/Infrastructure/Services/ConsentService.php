<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Infrastructure\Services;

use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\ValueObjects\UserId;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Modules\CookieConsent\Application\Analytics\CookieConsentUsageEvents;
use Modules\CookieConsent\Application\DTOs\CategoryDTO;
use Modules\CookieConsent\Application\DTOs\ConsentDTO;
use Modules\CookieConsent\Application\DTOs\CookieDTO;
use Modules\CookieConsent\Application\DTOs\SaveConsentDTO;
use Modules\CookieConsent\Application\Services\ConsentServiceInterface;
use Modules\CookieConsent\Application\Services\VisibleCategoriesServiceInterface;
use Modules\CookieConsent\Domain\Entities\CookieCategory;
use Modules\CookieConsent\Domain\Entities\CookieConsent;
use Modules\CookieConsent\Domain\Events\ConsentGranted;
use Modules\CookieConsent\Domain\Events\ConsentUpdated;
use Modules\CookieConsent\Domain\Exceptions\InvalidConsentException;
use Modules\CookieConsent\Domain\Repositories\CookieCategoryRepositoryInterface;
use Modules\CookieConsent\Domain\Repositories\CookieConsentRepositoryInterface;
use Modules\CookieConsent\Domain\Repositories\CookieRepositoryInterface;
use Modules\CookieConsent\Domain\Repositories\CookieScriptRepositoryInterface;
use Modules\CookieConsent\Domain\ValueObjects\ConsentId;
use Modules\CookieConsent\Domain\ValueObjects\ConsentPreferences;
use Modules\CookieConsent\Domain\ValueObjects\IpHash;
use Modules\CookieConsent\Domain\ValueObjects\VisitorId;

final readonly class ConsentService implements ConsentServiceInterface
{
    private const string SETTINGS_VERSION_KEY = 'cookie-consent.config_version';

    public function __construct(
        private CookieCategoryRepositoryInterface $categoryRepository,
        private CookieRepositoryInterface $cookieRepository,
        private CookieConsentRepositoryInterface $consentRepository,
        private CookieScriptRepositoryInterface $scriptRepository,
        private SettingsServiceInterface $settingsService,
        private TimezoneServiceInterface $timezone,
        private Container $container,
        private UsagePublisherInterface $usage,
    ) {}

    /**
     * @return array<CategoryDTO>
     */
    public function getCategories(): array
    {
        $categories = $this->categoryRepository->findAll();
        $result = [];

        foreach ($categories as $category) {
            $cookies = $this->cookieRepository->findByCategory($category->id());
            $cookieDTOs = array_map(
                CookieDTO::fromEntity(...),
                array_filter($cookies, fn ($cookie) => $cookie->isActive())
            );

            $hasScripts = array_filter(
                $this->scriptRepository->findByCategory($category->id()),
                fn ($script): bool => $script->isActive(),
            ) !== [];

            $result[] = CategoryDTO::fromEntity($category, array_values($cookieDTOs), $hasScripts);
        }

        return $result;
    }

    public function saveConsent(SaveConsentDTO $dto): ConsentDTO
    {
        // Validate required categories are accepted
        $requiredCategories = $this->categoryRepository->findRequired();
        foreach ($requiredCategories as $category) {
            if (! ($dto->preferences[$category->slug()] ?? false)) {
                throw InvalidConsentException::missingRequiredCategory($category->slug());
            }
        }

        // Check for existing consent
        $visitorId = VisitorId::fromString($dto->visitorId);
        $existingConsent = $this->consentRepository->findLatestByVisitor($visitorId);

        // Calculate expiry date
        $validityDays = (int) $this->settingsService->get('cookie-consent.consent_validity_days', 365);
        $consentedAt = CarbonImmutable::now();
        $expiresAt = $this->timezone->toDisplay($consentedAt)->modify("+{$validityDays} days");

        // Create new consent
        $consent = new CookieConsent(
            id: ConsentId::generate(),
            visitorId: $visitorId,
            ipHash: IpHash::fromIp($dto->ipAddress, (string) config('app.key')),
            userAgent: $dto->userAgent,
            preferences: ConsentPreferences::fromArray($dto->preferences),
            configVersion: $dto->configVersion,
            consentMethod: $dto->consentMethod,
            consentedAt: $consentedAt,
            expiresAt: $expiresAt,
            userId: $dto->userId !== null ? UserId::fromString($dto->userId) : null,
        );

        $this->consentRepository->save($consent);

        // Dispatch appropriate event
        if ($existingConsent instanceof CookieConsent) {
            event(new ConsentUpdated($consent, $existingConsent));
        } else {
            event(new ConsentGranted($consent));
        }

        $this->recordChoice($dto, ! $existingConsent instanceof CookieConsent);

        return ConsentDTO::fromEntity($consent);
    }

    public function getConsent(VisitorId $visitorId): ?ConsentDTO
    {
        $consent = $this->consentRepository->findLatestByVisitor($visitorId);

        if (! $consent instanceof CookieConsent) {
            return null;
        }

        return ConsentDTO::fromEntity($consent);
    }

    public function hasConsentFor(string $visitorId, string $categorySlug): bool
    {
        $consent = $this->consentRepository->findLatestByVisitor(
            VisitorId::fromString($visitorId)
        );

        if (! $consent instanceof CookieConsent || ! $consent->isValid()) {
            // Check if it's a required category
            $category = $this->categoryRepository->findBySlug($categorySlug);

            return $category instanceof CookieCategory && $category->isRequired();
        }

        return $consent->hasConsentFor($categorySlug);
    }

    public function getConfigVersion(): int
    {
        return (int) $this->settingsService->get(self::SETTINGS_VERSION_KEY, 1);
    }

    public function incrementConfigVersion(): void
    {
        $currentVersion = $this->getConfigVersion();
        $this->settingsService->set(self::SETTINGS_VERSION_KEY, (string) ($currentVersion + 1));
    }

    /**
     * Tells the usage analytics what was chosen: only closed values and a count, never the
     * visitor, the address, the browser, the account or which categories.
     */
    private function recordChoice(SaveConsentDTO $dto, bool $first): void
    {
        // Analytics must never cost a consent that is already saved: a retry would write a duplicate
        try {
            // The categories the banner offered: one it never asked about is not part of the choice
            // Resolved here, not injected: it is built over this service, so asking for it in the constructor loops
            $offered = $this->container->make(VisibleCategoriesServiceInterface::class)->getVisibleCategories();
            $optional = array_filter(
                $offered,
                static fn (CategoryDTO $category): bool => ! $category->isRequired,
            );
            $accepted = count(array_filter(
                $optional,
                static fn (CategoryDTO $category): bool => ($dto->preferences[$category->slug] ?? false) === true,
            ));

            $this->usage->record(CookieConsentUsageEvents::CHOICE_MADE, [
                'choice' => CookieConsentUsageEvents::choice(count($optional), $accepted),
                'categories_bucket' => $accepted,
                'first' => $first,
                'surface' => CookieConsentUsageEvents::surface($dto->surface),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not record the cookie choice usage event.', ['exception' => $e::class]);
        }
    }
}
