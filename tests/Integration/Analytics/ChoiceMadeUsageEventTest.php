<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Integration\Analytics;

use Illuminate\Support\Str;
use Modules\CookieConsent\Application\DTOs\SaveConsentDTO;
use Modules\CookieConsent\Application\Services\ConsentServiceInterface;
use Modules\CookieConsent\Application\Services\VisibleCategoriesServiceInterface;
use Modules\CookieConsent\CookieConsentServiceProvider;
use Modules\CookieConsent\Domain\Enums\ConsentMethod;
use Modules\CookieConsent\Domain\Exceptions\InvalidConsentException;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieCategoryModel;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieConsentModel;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieModel;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Analytics\FakeUsagePublisher;
use Tests\Support\Analytics\InteractsWithUsageEvents;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Saving a choice tells the usage analytics (core#943) what was chosen, in closed values and
 * buckets, never who chose it.
 */
final class ChoiceMadeUsageEventTest extends ModuleTestCase
{
    use InteractsWithUsageEvents;

    protected ?string $moduleName = 'cookie-consent';

    protected bool $autoEnableModule = true;

    private FakeUsagePublisher $usage;

    protected function setUp(): void
    {
        parent::setUp();

        CookieModel::query()->delete();
        CookieCategoryModel::query()->delete();

        $this->usage = $this->fakeUsageEvents();
    }

    protected function tearDown(): void
    {
        $this->usage->assertNothingUndeclared();

        parent::tearDown();
    }

    public function test_the_declarations_are_valid(): void
    {
        $this->assertUsageEventsAreValid(new CookieConsentServiceProvider($this->app));
    }

    public function test_accepting_every_optional_category_is_accept_all(): void
    {
        $this->category('necessary', required: true);
        $this->category('analytics');
        $this->category('marketing');

        $this->save(['necessary' => true, 'analytics' => true, 'marketing' => true]);

        $this->usage->assertRecorded('cookie-consent.choice.made', [
            'choice' => 'accept_all',
            'categories_bucket' => '2-5',
            'first' => true,
            'surface' => 'other',
        ]);
    }

    public function test_accepting_no_optional_category_is_reject_all(): void
    {
        $this->category('necessary', required: true);
        $this->category('analytics');

        $this->save(['necessary' => true, 'analytics' => false]);

        $this->usage->assertRecorded('cookie-consent.choice.made', [
            'choice' => 'reject_all',
            'categories_bucket' => '0',
            'first' => true,
            'surface' => 'other',
        ]);
    }

    public function test_accepting_some_is_custom(): void
    {
        $this->category('necessary', required: true);
        $this->category('analytics');
        $this->category('marketing');

        $this->save(['necessary' => true, 'analytics' => true, 'marketing' => false]);

        $this->usage->assertRecorded('cookie-consent.choice.made', [
            'choice' => 'custom',
            'categories_bucket' => '1',
            'first' => true,
            'surface' => 'other',
        ]);
    }

    public function test_without_optional_categories_the_choice_is_reject_all(): void
    {
        $this->category('necessary', required: true);

        $this->save(['necessary' => true]);

        $this->usage->assertRecorded('cookie-consent.choice.made', [
            'choice' => 'reject_all',
            'categories_bucket' => '0',
            'first' => true,
            'surface' => 'other',
        ]);
    }

    public function test_a_category_the_banner_does_not_offer_does_not_change_the_choice(): void
    {
        $this->category('necessary', required: true);
        $this->category('analytics');
        // Optional but with nothing behind it: never asked about, so never submitted
        CookieCategoryModel::create([
            'id' => (string) Str::uuid(),
            'name' => 'Empty',
            'slug' => 'empty',
            'description' => 'Nothing behind it',
            'is_required' => false,
            'is_system' => false,
            'sort_order' => 99,
            'consent_mode_keys' => [],
        ]);

        $this->save(['necessary' => true, 'analytics' => true]);

        $this->usage->assertRecorded('cookie-consent.choice.made', [
            'choice' => 'accept_all',
            'categories_bucket' => '1',
            'first' => true,
            'surface' => 'other',
        ]);
    }

    public function test_an_update_is_not_a_first_choice(): void
    {
        $this->category('necessary', required: true);
        $this->category('analytics');
        $visitor = (string) Str::uuid();

        $this->save(['necessary' => true, 'analytics' => false], visitor: $visitor);
        $this->save(['necessary' => true, 'analytics' => true], visitor: $visitor);

        $this->usage->assertRecorded('cookie-consent.choice.made', [
            'choice' => 'reject_all',
            'categories_bucket' => '0',
            'first' => true,
            'surface' => 'other',
        ]);
        $this->usage->assertRecorded('cookie-consent.choice.made', [
            'choice' => 'accept_all',
            'categories_bucket' => '1',
            'first' => false,
            'surface' => 'other',
        ]);
    }

    public function test_the_surface_is_told_by_the_client(): void
    {
        $this->category('necessary', required: true);
        $this->category('analytics');

        $this->save(['necessary' => true, 'analytics' => true], surface: 'banner');
        $this->save(['necessary' => true, 'analytics' => true], surface: 'preferences');

        $this->usage->assertRecorded('cookie-consent.choice.made', ['choice' => 'accept_all', 'categories_bucket' => '1', 'first' => true, 'surface' => 'banner']);
        $this->usage->assertRecorded('cookie-consent.choice.made', ['choice' => 'accept_all', 'categories_bucket' => '1', 'first' => true, 'surface' => 'preferences']);
    }

    public function test_an_unknown_surface_is_other(): void
    {
        $this->category('necessary', required: true);

        $this->save(['necessary' => true], surface: 'somewhere-else');

        $this->usage->assertRecorded('cookie-consent.choice.made', ['choice' => 'reject_all', 'categories_bucket' => '0', 'first' => true, 'surface' => 'other']);
    }

    public function test_a_choice_that_is_refused_records_nothing(): void
    {
        $this->category('necessary', required: true);

        try {
            $this->save(['necessary' => false]);
            $this->fail('A choice without the required categories must be refused.');
        } catch (InvalidConsentException) {
            // Expected
        }

        $this->usage->assertNothingRecorded();
    }

    public function test_the_request_carries_the_surface_to_the_event(): void
    {
        $this->category('necessary', required: true);
        $this->category('analytics');

        $this->postJson('/consentimiento-cookies/consentir', [
            'visitor_id' => (string) Str::uuid(),
            'preferences' => ['necessary' => true, 'analytics' => true],
            'config_version' => 1,
            'surface' => 'preferences',
        ])->assertCreated();

        $this->usage->assertRecorded('cookie-consent.choice.made', ['choice' => 'accept_all', 'categories_bucket' => '1', 'first' => true, 'surface' => 'preferences']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unusableSurfaces(): array
    {
        return [
            'unknown text' => ['whatever'],
            'other' => ['other'],
            'an array' => [['banner']],
        ];
    }

    #[DataProvider('unusableSurfaces')]
    public function test_a_surface_that_is_not_usable_never_stops_the_consent(mixed $surface): void
    {
        $this->category('necessary', required: true);

        $this->postJson('/consentimiento-cookies/consentir', [
            'visitor_id' => (string) Str::uuid(),
            'preferences' => ['necessary' => true],
            'config_version' => 1,
            'surface' => $surface,
        ])->assertCreated();

        $this->usage->assertRecorded('cookie-consent.choice.made', ['choice' => 'reject_all', 'categories_bucket' => '0', 'first' => true, 'surface' => 'other']);
    }

    public function test_a_failure_while_deriving_the_event_keeps_the_saved_consent(): void
    {
        $this->category('necessary', required: true);
        $this->app->bind(VisibleCategoriesServiceInterface::class, static function (): never {
            throw new RuntimeException('broken');
        });

        $this->postJson('/consentimiento-cookies/consentir', [
            'visitor_id' => (string) Str::uuid(),
            'preferences' => ['necessary' => true],
            'config_version' => 1,
        ])->assertCreated();

        $this->assertSame(1, CookieConsentModel::query()->count());
        $this->usage->assertNothingRecorded();
    }

    /**
     * @param  array<string, bool>  $preferences
     */
    private function save(array $preferences, ?string $visitor = null, ?string $surface = null): void
    {
        $this->app->make(ConsentServiceInterface::class)->saveConsent(new SaveConsentDTO(
            visitorId: $visitor ?? (string) Str::uuid(),
            preferences: $preferences,
            configVersion: 1,
            consentMethod: ConsentMethod::Banner,
            ipAddress: '203.0.113.9',
            userAgent: 'Test agent',
            surface: $surface,
        ));
    }

    /** A category the banner offers: required ones always, optional ones with an active cookie. */
    private function category(string $slug, bool $required = false): void
    {
        $id = (string) Str::uuid();

        CookieCategoryModel::create([
            'id' => $id,
            'name' => "Category {$slug}",
            'slug' => $slug,
            'description' => 'Test category',
            'is_required' => $required,
            'is_system' => false,
            'sort_order' => CookieCategoryModel::query()->count() + 1,
            'consent_mode_keys' => [],
        ]);

        CookieModel::create([
            'id' => (string) Str::uuid(),
            'category_id' => $id,
            'name' => "cookie_{$slug}",
            'provider' => 'Example',
            'purpose' => 'Test cookie',
            'duration' => '1 año',
            'type' => 'first_party',
            'is_active' => true,
        ]);
    }
}
