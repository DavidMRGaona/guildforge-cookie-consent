<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Integration\PersonalData;

use App\Application\Services\UserServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Modules\CookieConsent\Application\DTOs\SaveConsentDTO;
use Modules\CookieConsent\Application\Services\ConsentServiceInterface;
use Modules\CookieConsent\Domain\Enums\ConsentMethod;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieCategoryModel;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieConsentModel;
use PHPUnit\Framework\Attributes\RequiresEnvironmentVariable;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An anonymization still running when the banner saves a choice, on two real connections
 * (PostgreSQL only: SQLite has no row locks). The save must wait for it and, once it commits,
 * keep the choice anonymized.
 *
 * The rows are committed, so the second connection sees them: the database is migrated again for
 * whatever test comes next.
 */
// Skipped before anything boots: with no wrapping transaction, booting on SQLite would leave the
// in-memory database marked as migrated for the next test classes
#[RequiresEnvironmentVariable('DB_CONNECTION', 'pgsql')]
final class ErasureRaceTest extends ModuleTestCase
{
    use RefreshDatabase;

    private const string SECOND = 'cookie_consent_race';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    protected ?string $moduleName = 'cookie-consent';

    protected bool $autoEnableModule = true;

    private string $first;

    protected function setUp(): void
    {
        parent::setUp();

        $this->first = (string) config('database.default');
        config(['database.connections.'.self::SECOND => config('database.connections.'.$this->first)]);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->first);

        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        DB::purge(self::SECOND);
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    public function test_saving_a_choice_waits_for_the_erasure_and_then_keeps_it_anonymized(): void
    {
        $user = UserModel::factory()->create();
        $preferences = CookieCategoryModel::query()->pluck('slug')->mapWithKeys(static fn (string $slug): array => [$slug => true])->all();
        $save = fn () => $this->app->make(ConsentServiceInterface::class)->saveConsent(new SaveConsentDTO(
            visitorId: '0f8fad5b-d9cb-469f-a165-70867728950e',
            preferences: $preferences,
            configVersion: 1,
            consentMethod: ConsentMethod::Banner,
            ipAddress: '203.0.113.7',
            userAgent: 'Firefox',
            userId: (string) $user->id,
        ));

        // The whole anonymization, left uncommitted: its row locks stay held
        DB::beginTransaction();
        $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id);

        try {
            $this->onSecond($save);
            $this->fail('It did not wait for the erasure');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
            $this->assertStringContainsString('for no key update', $exception->getSql());
        }

        DB::commit();
        $this->onSecond($save);

        $row = CookieConsentModel::query()->sole();
        $this->assertNull($row->user_id);
        $this->assertSame('', $row->ip_hash);
        $this->assertSame('', $row->user_agent);
    }

    private function onSecond(callable $work): void
    {
        DB::setDefaultConnection(self::SECOND);

        try {
            DB::statement("SET lock_timeout = '300ms'");
            $work();
        } finally {
            DB::setDefaultConnection($this->first);
        }
    }
}
