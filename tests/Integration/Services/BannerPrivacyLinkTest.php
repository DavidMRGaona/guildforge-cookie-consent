<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Integration\Services;

use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use Modules\CookieConsent\Application\Services\BannerConfigServiceInterface;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The banner never links a legal page of the site that nobody has published: it would lead to a 404.
 * An empty address is what the banner draws without the link.
 */
final class BannerPrivacyLinkTest extends ModuleTestCase
{
    protected ?string $moduleName = 'cookie-consent';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://www.example.org']);
    }

    #[TestWith([null])]
    #[TestWith(['/politica-de-privacidad'])]
    #[TestWith(['/politica-de-privacidad/?desde=banner#datos'])]
    #[TestWith(['https://www.example.org/politica-de-privacidad'])]
    #[TestWith(['https://example.org/politica-de-privacidad'])]
    public function test_the_link_goes_and_comes_back_with_the_page(?string $url): void
    {
        $settings = app(SettingsServiceInterface::class);

        if ($url !== null) {
            $settings->set('cookie-consent.privacy_policy_url', $url);
        }

        $settings->set('legal_privacy_content', '<p>Política</p>');
        $settings->set('legal_privacy_published', '0');
        $this->assertSame('', $this->address());

        $settings->set('legal_privacy_published', '1');
        $this->assertSame($url ?? '/politica-de-privacidad', $this->address());
    }

    #[TestWith(['https://www.example.com/politica-de-privacidad'])]
    #[TestWith(['https://wwwexample.org/politica-de-privacidad'])]
    #[TestWith(['/nosotros'])]
    #[TestWith([''])]
    public function test_any_other_address_stays(string $url): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('legal_privacy_published', '0');
        $settings->set('cookie-consent.privacy_policy_url', $url);

        $this->assertSame($url, $this->address());
    }

    public function test_without_knowing_whether_it_is_published_the_banner_goes_without_the_link(): void
    {
        $legalPages = Mockery::mock(LegalPageServiceInterface::class);
        $legalPages->allows('isValidSlug')->andReturnTrue();
        $legalPages->allows('getPublishedTitles')->andThrow(new RuntimeException('down'));
        $this->app->instance(LegalPageServiceInterface::class, $legalPages);
        $log = Log::spy();

        $this->assertSame('', $this->address());
        $this->assertSame('', $this->address());

        $log->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message, array $context = []): bool => $context === ['exception' => RuntimeException::class])
            ->once();
    }

    /**
     * Each page builds the banner's settings several times
     */
    public function test_which_pages_are_published_is_asked_once_per_request(): void
    {
        $legalPages = $this->legalPagesWithThePolicy();

        // The module writes its scripts into the answer, so the page is read from the HTML
        $this->get('/')->assertOk()->assertSee('"privacyUrl":"\/politica-de-privacidad"', false);
        $legalPages->shouldHaveReceived('getPublishedTitles')->once();

        $this->app->forgetScopedInstances();
        $this->get('/')->assertOk();
        $legalPages->shouldHaveReceived('getPublishedTitles')->twice();
    }

    /**
     * The registry of declared cookies lives as long as a queue worker, and holds the banner's settings
     */
    public function test_whoever_outlives_the_request_does_not_keep_the_answer(): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('legal_privacy_content', '<p>Política</p>');
        $settings->set('legal_privacy_published', '1');
        $banner = app(BannerConfigServiceInterface::class);
        $this->assertSame('/politica-de-privacidad', $banner->getBannerConfig()->texts['privacyUrl']);

        $settings->set('legal_privacy_published', '0');
        $this->app->forgetScopedInstances();

        $this->assertSame('', $banner->getBannerConfig()->texts['privacyUrl']);
    }

    private function legalPagesWithThePolicy(): LegalPageServiceInterface&MockInterface
    {
        $legalPages = Mockery::spy(LegalPageServiceInterface::class);
        $legalPages->allows('isValidSlug')->andReturnUsing(static fn (string $slug): bool => $slug === 'politica-de-privacidad');
        $legalPages->allows('getPublishedTitles')->andReturn(['politica-de-privacidad' => 'Política de privacidad']);
        $this->app->instance(LegalPageServiceInterface::class, $legalPages);

        return $legalPages;
    }

    private function address(): string
    {
        // As the next request reads it
        $this->app->forgetScopedInstances();

        return app(BannerConfigServiceInterface::class)->getBannerConfig()->texts['privacyUrl'];
    }
}
