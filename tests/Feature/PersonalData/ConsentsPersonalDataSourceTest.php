<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Modules\CookieConsent\Domain\Repositories\CookieConsentRepositoryInterface;
use Modules\CookieConsent\Domain\ValueObjects\ConsentId;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieCategoryModel;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieConsentModel;
use Modules\CookieConsent\Infrastructure\PersonalData\ConsentsPersonalDataSource;
use Modules\CookieConsent\Tests\Support\CreatesConsents;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

/**
 * The record of an account's cookie choices, handed over and taken away from the account through
 * the core's contract (cookie-consent#106).
 */
final class ConsentsPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use CreatesConsents;

    protected ?string $moduleName = 'cookie-consent';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ConsentsPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $this->consent((string) $subject->userId());
    }

    protected function personalDataTables(): array
    {
        return ['cookie_consent_consents'];
    }

    public function test_the_copy_names_the_categories_and_tells_the_dates_in_the_display_zone(): void
    {
        config(['app.display_timezone' => 'Europe/Madrid']);
        $this->category('tmk-analytics', 'Analítica');
        $this->category('tmk-necessary', 'Necesarias');
        $user = UserModel::factory()->create();
        $consent = $this->consent((string) $user->id, [
            'preferences' => ['tmk-necessary' => true, 'tmk-analytics' => false, 'tmk-gone' => true],
            'consented_at' => Carbon::parse('2026-01-15 23:30:00', 'UTC'),
            'expires_at' => Carbon::parse('2027-01-15 23:30:00', 'UTC'),
        ]);

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $user->id));

        $this->assertSame($consent->visitor_id, $export->data['consents'][0]['visitor_id']);
        $this->assertSame($consent->ip_hash, $export->data['consents'][0]['ip_hash']);
        $this->assertSame(['tmk-necessary' => true, 'tmk-analytics' => false, 'tmk-gone' => true], $export->data['consents'][0]['preferences']);

        $field = static fn (string $name): string => __('cookie-consent::personal_data.consents.fields.'.$name);
        $this->assertStringContainsString('16/01/2026 00:30', $export->records[0]->title);
        $this->assertSame([
            $field('accepted') => 'Necesarias, '.__('cookie-consent::personal_data.consents.removed_category'),
            $field('rejected') => 'Analítica',
            $field('method') => $consent->consent_method->getLabel(),
            $field('browser') => $consent->user_agent,
            $field('expires_at') => '16/01/2027 00:30',
        ], $export->records[0]->fields);
    }

    public function test_erasing_keeps_the_choice_and_nothing_that_says_whose_it_was(): void
    {
        $user = UserModel::factory()->create();
        $other = UserModel::factory()->create();
        $first = $this->consent((string) $user->id);
        $second = $this->consent((string) $user->id, ['visitor_id' => $first->visitor_id]);
        $kept = $this->consent((string) $other->id);

        $erasure = $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount((string) $user->id));

        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $erasure->outcome);
        $visitors = [];

        foreach ([$first, $second] as $consent) {
            $row = CookieConsentModel::query()->findOrFail($consent->id);
            $this->assertNull($row->user_id);
            $this->assertSame('', $row->ip_hash);
            $this->assertSame('', $row->user_agent);
            $this->assertNotSame($consent->visitor_id, $row->visitor_id);
            $this->assertSame($consent->preferences, $row->preferences);
            $this->assertSame($consent->config_version, $row->config_version);
            $this->assertEquals($consent->consented_at->getTimestamp(), $row->consented_at->getTimestamp());
            $this->assertEquals($consent->expires_at->getTimestamp(), $row->expires_at->getTimestamp());
            $visitors[] = $row->visitor_id;
        }

        $this->assertNotSame($visitors[0], $visitors[1], 'Nothing may still tie the rows to each other.');
        $this->assertSame((string) $other->id, CookieConsentModel::query()->findOrFail($kept->id)->user_id);
        $this->assertSame($kept->ip_hash, CookieConsentModel::query()->findOrFail($kept->id)->ip_hash);
    }

    /** A date written by the erasure would be the same in every row, and that of the account: it would tie them again */
    public function test_erasing_writes_no_date_on_the_rows(): void
    {
        Carbon::setTestNow('2026-03-01 10:00:00');
        $user = UserModel::factory()->create();
        $first = $this->consent((string) $user->id);
        Carbon::setTestNow('2026-04-01 10:00:00');
        $second = $this->consent((string) $user->id);
        Carbon::setTestNow('2026-05-01 10:00:00');

        $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount((string) $user->id));

        foreach ([$first, $second] as $consent) {
            $this->assertSame(
                $consent->updated_at?->getTimestamp(),
                CookieConsentModel::query()->findOrFail($consent->id)->updated_at?->getTimestamp(),
            );
        }
    }

    public function test_an_account_without_choices_is_answered_as_erased(): void
    {
        $erasure = $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount((string) UserModel::factory()->create()->id));

        $this->assertSame(PersonalDataErasureOutcome::Erased, $erasure->outcome);
    }

    public function test_anonymizing_through_the_core_takes_the_choices_from_the_account(): void
    {
        $user = UserModel::factory()->create();
        $consent = $this->consent((string) $user->id);

        $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id);

        $this->assertNull(CookieConsentModel::query()->findOrFail($consent->id)->user_id);
    }

    public function test_an_anonymized_record_can_still_be_read(): void
    {
        $user = UserModel::factory()->create();
        $consent = $this->consent((string) $user->id);
        $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount((string) $user->id));

        $read = $this->app->make(CookieConsentRepositoryInterface::class)->findById(ConsentId::fromString($consent->id));

        $this->assertNotNull($read);
        $this->assertSame('', $read->ipHash()->value());
    }

    public function test_a_choice_sent_after_the_account_was_anonymized_is_kept_anonymized(): void
    {
        $gone = UserModel::factory()->create(['anonymized_at' => now(), 'deleted_at' => now()]);
        $visitorId = '0f8fad5b-d9cb-469f-a165-70867728950e';

        $this->sendChoice($gone, $visitorId);

        $row = CookieConsentModel::query()->sole();
        $this->assertNull($row->user_id);
        $this->assertSame('', $row->ip_hash);
        $this->assertSame('', $row->user_agent);
        $this->assertNotSame($visitorId, $row->visitor_id);
    }

    public function test_a_choice_of_a_deactivated_account_keeps_it(): void
    {
        $leaving = UserModel::factory()->create(['deleted_at' => now()]);
        $visitorId = '7c9e6679-7425-40de-944b-e07fc1f90ae7';

        $this->sendChoice($leaving, $visitorId);

        $row = CookieConsentModel::query()->sole();
        $this->assertSame((string) $leaving->id, $row->user_id);
        $this->assertSame($visitorId, $row->visitor_id);
        $this->assertNotSame('', $row->ip_hash);
    }

    private function sendChoice(UserModel $user, string $visitorId): void
    {
        $this->actingAs($user)->postJson('/consentimiento-cookies/consentir', [
            'visitor_id' => $visitorId,
            'preferences' => CookieCategoryModel::query()->pluck('slug')->mapWithKeys(static fn (string $slug): array => [$slug => true])->all(),
            'config_version' => 1,
        ])->assertCreated();
    }

    /**
     * A table or column the module gains has to be given to a source here, or said to hold nothing
     * about anybody.
     */
    public function test_every_table_and_column_of_the_module_is_accounted_for(): void
    {
        $accounted = [
            // cookie-consent.consents
            'cookie_consent_consents' => [
                'id', 'visitor_id', 'user_id', 'ip_hash', 'user_agent', 'preferences', 'config_version',
                'consent_method', 'consented_at', 'expires_at', 'created_at', 'updated_at',
            ],
            // What the site declares about its cookies: nothing about anybody
            'cookie_consent_categories' => ['id', 'name', 'slug', 'description', 'is_required', 'is_system', 'sort_order', 'consent_mode_keys', 'created_at', 'updated_at'],
            'cookie_consent_cookies' => ['id', 'category_id', 'name', 'provider', 'domain', 'purpose', 'type', 'duration', 'is_active', 'created_at', 'updated_at'],
            'cookie_consent_scripts' => ['id', 'category_id', 'name', 'description', 'script_head', 'script_body_start', 'script_body_end', 'noscript_content', 'sort_order', 'is_active', 'created_at', 'updated_at'],
        ];

        $tables = array_values(array_filter(
            array_column(Schema::getTables(), 'name'),
            static fn (string $table): bool => str_starts_with($table, 'cookie_consent_'),
        ));

        $this->assertEqualsCanonicalizing(array_keys($accounted), $tables, 'A new table needs a source or a reason why it holds nothing about a person.');

        foreach ($accounted as $table => $columns) {
            $this->assertEqualsCanonicalizing($columns, Schema::getColumnListing($table), "A new column of {$table} needs a source or a reason why it holds nothing about a person.");
        }
    }

    private function category(string $slug, string $name): void
    {
        CookieCategoryModel::query()->create(['name' => $name, 'slug' => $slug, 'description' => 'Texto']);
    }
}
