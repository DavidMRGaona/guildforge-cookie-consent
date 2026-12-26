<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Modules\CookieConsent\Console\Commands\CleanConsentsCommand;
use Modules\CookieConsent\Infrastructure\PersonalData\ConsentsPersonalDataSource;
use Modules\CookieConsent\Tests\Support\CreatesConsents;
use Tests\Support\Legal\PrivacyPolicyPiecesTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * What the privacy policy says of the cookie choices (cookie-consent#126), against what the module does.
 */
final class PrivacyPolicyPiecesTest extends PrivacyPolicyPiecesTestCase
{
    use CreatesConsents;

    protected ?string $moduleName = 'cookie-consent';

    public function test_the_policy_is_written_with_the_text_of_the_module(): void
    {
        $policy = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();

        $this->assertContains('cookie-consent', $policy->ownTextModules);
        $this->assertNotContains('cookie-consent', $policy->reserveModules);
        $this->assertNotContains('cookie-consent', array_map(static fn ($gap): string => $gap->module, $policy->gaps));

        foreach (['<h3>Elección sobre las cookies</h3>', 'Registro de su elección sobre las cookies:', 'búsquedas, su elección sobre las cookies y sus preferencias de avisos'] as $said) {
            $this->assertStringContainsString($said, $policy->html);
        }
    }

    /**
     * «hasta que caduca, aunque antes la cambie por otra, y después durante…» the period the site chose
     */
    public function test_a_choice_goes_when_the_policy_says(): void
    {
        $said = $this->policyPieces();
        $this->assertStringContainsString('Cada elección se guarda hasta que caduca, aunque antes la cambie por otra, y después durante '.RetentionLabel::CookieConsentLog->token().'.', $said->uses[0]->retention);
        $this->assertStringContainsString('Hasta que cada elección caduca, aunque antes la cambie por otra, y después durante '.RetentionLabel::CookieConsentLog->token().'.', $said->retention[0]->text);
        $this->app->make(Kernel::class)->registerCommand($this->app->make(CleanConsentsCommand::class));
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::CookieConsentLog, 2));

        $this->travelTo('2026-01-10 12:00:00');
        $replaced = $this->consent();
        $this->travelTo('2026-06-10 12:00:00');
        $last = $this->consent(attributes: ['visitor_id' => $replaced->visitor_id]);

        $this->travelTo('2029-01-09 12:00:00');
        Artisan::call(CleanConsentsCommand::class);
        $this->assertDatabaseCount('cookie_consent_consents', 2);

        $this->travelTo('2029-01-11 12:00:00');
        Artisan::call(CleanConsentsCommand::class);
        $this->assertDatabaseMissing('cookie_consent_consents', ['id' => $replaced->id]);
        $this->assertDatabaseHas('cookie_consent_consents', ['id' => $last->id]);
    }

    /**
     * «queda qué eligió y cuándo, como prueba, sin nada que diga de quién son», of the choices made signed in.
     * Those made signed out wait for their own time.
     */
    public function test_an_anonymized_account_leaves_the_choice_and_nothing_of_whose_it_was_as_the_policy_says(): void
    {
        $this->assertStringContainsString('Al anonimizar la cuenta, de las elecciones que hizo con la sesión iniciada queda qué eligió y cuándo, como prueba, sin nada que diga de quién son. Las que hizo sin iniciarla no están unidas a su cuenta y se borran cuando cumplen su plazo.', $this->policyPieces()->uses[0]->retention);
        $user = UserModel::factory()->create();
        $consent = $this->consent((string) $user->id);
        $signedOut = $this->consent(attributes: ['visitor_id' => $consent->visitor_id]);

        $this->app->make(ConsentsPersonalDataSource::class)->eraseFor(PersonalDataSubject::forAccount((string) $user->id));

        $left = $consent->fresh();
        $this->assertNotNull($left);
        $this->assertSame([null, '', ''], [$left->user_id, $left->ip_hash, $left->user_agent]);
        $this->assertNotSame($consent->visitor_id, $left->visitor_id);
        $this->assertSame($consent->preferences, $left->preferences);
        $this->assertTrue($consent->consented_at->equalTo($left->consented_at));

        // The same browser without signing in: never tied to the account, before or after
        $this->assertNull($signedOut->user_id);
        $this->assertEquals($signedOut->getAttributes(), $signedOut->fresh()?->getAttributes());
    }
}
