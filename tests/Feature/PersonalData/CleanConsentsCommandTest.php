<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Feature\PersonalData;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Modules\CookieConsent\Console\Commands\CleanConsentsCommand;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieConsentModel;
use Modules\CookieConsent\Tests\Support\CreatesConsents;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * The daily cleaning of the record of choices (cookie-consent#106): a choice is deleted once it
 * expired longer ago than the «Privacidad» page keeps it.
 */
final class CleanConsentsCommandTest extends ModuleTestCase
{
    use CreatesConsents;

    protected ?string $moduleName = 'cookie-consent';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-15 12:00:00');
        // The module is booted after the console application exists, so its commands have to be
        // added to it by hand
        $this->app->make(Kernel::class)->registerCommand($this->app->make(CleanConsentsCommand::class));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_deletes_what_expired_longer_ago_than_the_period(): void
    {
        $this->policy(FakeRetentionPolicy::defaults());
        $old = $this->consent(attributes: ['expires_at' => Carbon::parse('2023-06-15 11:59:59')]);
        $justInside = $this->consent(attributes: ['expires_at' => Carbon::parse('2023-06-15 12:00:00')]);
        $inForce = $this->consent(attributes: ['expires_at' => Carbon::parse('2027-01-01')]);

        $this->clean();

        $this->assertNull(CookieConsentModel::query()->find($old->id));
        $this->assertNotNull(CookieConsentModel::query()->find($justInside->id));
        $this->assertNotNull(CookieConsentModel::query()->find($inForce->id));
    }

    public function test_it_reads_the_period_each_time_and_deletes_in_batches(): void
    {
        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::CookieConsentLog, 1));

        for ($i = 0; $i < 501; $i++) {
            $this->consent(attributes: ['expires_at' => Carbon::parse('2025-06-01')]);
        }

        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $log) use (&$logged): void {
            $logged[] = $log;
        });

        $this->clean();

        $this->assertSame(0, CookieConsentModel::query()->count());
        $this->assertCount(1, $logged);
        $this->assertSame(['deleted' => 501, 'unlinked' => 0], $logged[0]->context);
    }

    public function test_it_deletes_nothing_when_the_period_cannot_be_read(): void
    {
        $this->policy(FakeRetentionPolicy::failing());
        $old = $this->consent(attributes: ['expires_at' => Carbon::parse('2000-01-01')]);

        $this->clean();

        $this->assertNotNull(CookieConsentModel::query()->find($old->id));
    }

    /** Anonymized while the module was off, or before it offered the source */
    public function test_it_takes_an_anonymized_account_off_the_choices_it_still_has(): void
    {
        $this->policy(FakeRetentionPolicy::failing());
        $gone = UserModel::factory()->create(['anonymized_at' => now(), 'deleted_at' => now()]);
        $leaving = UserModel::factory()->create(['deleted_at' => now()]);
        $deleted = $this->consent((string) Str::uuid());
        $left = $this->consent((string) $gone->id);
        $kept = $this->consent((string) $leaving->id);
        Carbon::setTestNow('2026-07-01 12:00:00');

        $this->clean();

        $row = CookieConsentModel::query()->findOrFail($left->id);
        $this->assertNull($row->user_id);
        $this->assertSame('', $row->ip_hash);
        $this->assertSame('', $row->user_agent);
        // Unlinked in one run: a date written by it would tie the rows of one account again
        $this->assertSame($left->updated_at?->getTimestamp(), $row->updated_at?->getTimestamp());
        $this->assertNull(CookieConsentModel::query()->findOrFail($deleted->id)->user_id);
        $this->assertSame((string) $leaving->id, CookieConsentModel::query()->findOrFail($kept->id)->user_id);
    }

    public function test_it_runs_every_day(): void
    {
        $commands = array_map(
            static fn ($event): string => $event->command.' '.$event->expression,
            $this->app->make(Schedule::class)->events(),
        );

        $this->assertNotEmpty(array_filter($commands, static fn (string $event): bool => str_contains($event, 'cookie-consent:clean-consents') && str_ends_with($event, '0 0 * * *')));
    }

    private function clean(): void
    {
        $command = $this->artisan('cookie-consent:clean-consents');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful()->run();
    }

    private function policy(FakeRetentionPolicy $policy): void
    {
        $this->app->instance(RetentionPolicyInterface::class, $policy);
    }
}
