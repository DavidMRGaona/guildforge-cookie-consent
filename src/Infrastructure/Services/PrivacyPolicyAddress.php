<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Infrastructure\Services;

use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Where the banner links the privacy policy. Empty, which leaves the link out, while the address is a
 * legal page of the site that nobody has published, or when that cannot be checked: it would be a 404.
 *
 * Every page builds the banner's settings several times, and which pages are published is read from the
 * settings of each one: worked out once per address and request. Bound scoped, so whoever outlives the
 * request asks the container for it each time and never keeps it.
 */
final class PrivacyPolicyAddress
{
    private const string DEFAULT = '/politica-de-privacidad';

    /** @var array<string, string> What to link, by the address in the settings */
    private array $links = [];

    public function __construct(
        private readonly SettingsServiceInterface $settings,
        private readonly LegalPageServiceInterface $legalPages,
    ) {}

    public function get(): string
    {
        $url = (string) $this->settings->get('cookie-consent.privacy_policy_url', self::DEFAULT);

        return $this->links[$url] ??= $this->linkFor($url);
    }

    private function linkFor(string $url): string
    {
        $page = $this->pageOfTheSite($url);

        if ($page === null || ! $this->legalPages->isValidSlug($page)) {
            return $url;
        }

        try {
            return isset($this->legalPages->getPublishedTitles()[$page]) ? $url : '';
        } catch (Throwable $exception) {
            $this->report($exception);

            return '';
        }
    }

    /**
     * The path of an address of this site, without slashes at the ends; null for any other
     */
    private function pageOfTheSite(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['path'])) {
            return null;
        }

        $hosts = array_map(
            fn (string $address): string => $this->withoutWww((string) parse_url($address, PHP_URL_HOST)),
            [(string) config('app.url'), url('/')],
        );

        if (isset($parts['host']) && ! in_array($this->withoutWww($parts['host']), $hosts, true)) {
            return null;
        }

        return trim(rawurldecode($parts['path']), '/');
    }

    private function withoutWww(string $host): string
    {
        return (string) preg_replace('/\Awww\./', '', strtolower($host));
    }

    /**
     * Once an hour: the banner's settings go with every page
     */
    private function report(Throwable $exception): void
    {
        try {
            $isFirst = Cache::add('cookie-consent:legal-check-failed', true, now()->addHour());
        } catch (Throwable) {
            $isFirst = true;
        }

        if ($isFirst) {
            Log::warning('[CookieConsent] Banner without its privacy policy link: whether the page is published could not be checked', [
                'exception' => $exception::class,
            ]);
        }
    }
}
