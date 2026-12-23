<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Feature\Filament;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\CookieConsent\Filament\Resources\CookieConsentResource;
use Modules\CookieConsent\Filament\Resources\CookieConsentResource\Pages\ListCookieConsents;
use Modules\CookieConsent\Filament\Resources\CookieConsentResource\Pages\ViewCookieConsent;
use Modules\CookieConsent\Infrastructure\Export\ConsentCsvExport;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieConsentModel;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Whose a consent is, said alike by the list, the record's page and the CSV (cookie-consent#114).
 */
final class ConsentUserTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'cookie-consent';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([CookieConsentResource::class]);
        $this->actingAsPanelAdmin();
    }

    public function test_an_active_account_goes_by_its_name(): void
    {
        $consent = $this->consent(UserModel::factory()->create(['name' => 'Ana Pérez']));

        $this->assertUserIsShownAs('Ana Pérez', $consent);
    }

    public function test_a_deactivated_account_goes_by_its_name_and_is_said_to_be_deactivated(): void
    {
        $account = UserModel::factory()->create(['name' => 'Ana Pérez']);
        $consent = $this->consent($account);
        $account->delete();

        $this->assertUserIsShownAs('Ana Pérez (cuenta desactivada)', $consent);
    }

    public function test_a_consent_without_an_account_is_anonymous(): void
    {
        $this->assertUserIsShownAs('Anónimo', $this->consent(null));
    }

    /** Anonymized while the module was off: the daily clean-up has not taken the account off yet */
    public function test_an_anonymized_account_is_anonymous_whatever_name_it_was_left_with(): void
    {
        $account = UserModel::factory()->create([
            'name' => 'Usuario eliminado',
            'anonymized_at' => now(),
            'deleted_at' => now(),
        ]);

        $this->assertUserIsShownAs('Anónimo', $this->consent($account));
    }

    public function test_the_consents_of_a_deactivated_account_are_found_by_its_name(): void
    {
        $account = UserModel::factory()->create(['name' => 'Ana Pérez']);
        $consent = $this->consent($account);
        $other = $this->consent(null);
        $account->delete();

        Livewire::test(ListCookieConsents::class)
            ->searchTable('Ana Pérez')
            ->assertCanSeeTableRecords([$consent])
            ->assertCanNotSeeTableRecords([$other]);
    }

    private function assertUserIsShownAs(string $expected, CookieConsentModel $consent): void
    {
        $list = Livewire::test(ListCookieConsents::class)->assertTableColumnStateSet('user.name', $expected, $consent);
        $this->assertStringContainsString($expected, $list->html());

        Livewire::test(ViewCookieConsent::class, ['record' => $consent->getRouteKey()])
            ->assertSchemaComponentStateSet('user.name', $expected, 'infolist');

        $this->assertSame($expected, $this->userInTheCsv());
    }

    private function userInTheCsv(): string
    {
        $output = fopen('php://memory', 'w+b');
        $this->assertNotFalse($output);
        app(ConsentCsvExport::class)->write(CookieConsentModel::query(), $output);
        rewind($output);
        fgets($output);

        return (string) (fgetcsv($output, separator: ';', escape: '')[1] ?? null);
    }

    private function consent(?UserModel $user): CookieConsentModel
    {
        return CookieConsentModel::create([
            'id' => (string) Str::uuid(),
            'visitor_id' => (string) Str::uuid(),
            'user_id' => $user?->getKey(),
            'ip_hash' => hash('sha256', '127.0.0.1'),
            'user_agent' => 'PHPUnit',
            'preferences' => ['necessary' => true],
            'config_version' => 1,
            'consent_method' => 'banner',
            'consented_at' => now(),
            'expires_at' => now()->addYear(),
        ]);
    }
}
