<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Integration\Services;

use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use Illuminate\Support\Facades\Log;
use Mockery;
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

    private function address(): string
    {
        $this->app->forgetInstance(BannerConfigServiceInterface::class);

        return app(BannerConfigServiceInterface::class)->getBannerConfig()->texts['privacyUrl'];
    }
}
