<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Console\Commands;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieConsentModel;
use Modules\CookieConsent\Infrastructure\PersonalData\ConsentAnonymizer;
use Throwable;

/**
 * The daily cleaning of the record of cookie choices (cookie-consent#106). A choice is deleted
 * once it expired longer ago than «Privacidad» keeps it, and one still tied to an account that is
 * anonymized or gone loses it. The log holds numbers only.
 */
final class CleanConsentsCommand extends Command
{
    private const int BATCH = 500;

    protected $signature = 'cookie-consent:clean-consents';

    protected $description = 'Delete the cookie choices kept past their period and unlink those of gone accounts';

    public function handle(RetentionPolicyInterface $retention, ConsentAnonymizer $anonymizer): int
    {
        $unlinked = 0;

        // One part failing leaves the other to run
        try {
            $unlinked = $anonymizer->ofGoneAccounts();
        } catch (Throwable $exception) {
            Log::warning('Cookie consent log: choices of gone accounts could not be unlinked', ['exception' => $exception::class]);
        }

        $deleted = $this->deleteExpired($retention);

        if ($deleted > 0 || $unlinked > 0) {
            Log::info('Cookie consent log cleaned', ['deleted' => $deleted, 'unlinked' => $unlinked]);
        }

        $this->info("Deleted: {$deleted}. Unlinked: {$unlinked}");

        return self::SUCCESS;
    }

    private function deleteExpired(RetentionPolicyInterface $retention): int
    {
        try {
            $period = $retention->period(RetentionPeriodKey::CookieConsentLog);
        } catch (RetentionPolicyUnavailableException) {
            // Already warned about by the reader, once a day
            $this->warn('The retention period could not be read: nothing was deleted.');

            return 0;
        }

        if (! $period instanceof RetentionPeriod) {
            return 0;
        }

        $before = $period->before(now()->toImmutable());
        $deleted = 0;

        do {
            // By id: PostgreSQL deletes have no limit
            $ids = CookieConsentModel::query()->where('expires_at', '<', $before)->orderBy('id')->limit(self::BATCH)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : CookieConsentModel::query()->whereKey($ids->all())->delete();
        } while ($ids->count() === self::BATCH);

        return $deleted;
    }
}
