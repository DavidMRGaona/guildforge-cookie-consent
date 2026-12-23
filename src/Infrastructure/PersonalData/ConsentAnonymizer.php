<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Infrastructure\PersonalData;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieConsentModel;

/**
 * Takes a record of a cookie choice away from whoever made it (cookie-consent#106): the account,
 * the fingerprint of the address and the browser go, and the visitor identifier, which the
 * person's browser still holds, is replaced by a new random one in each row. The choice, its
 * version and its dates stay: they show what was consented to and when (art. 7.1 GDPR).
 */
final class ConsentAnonymizer
{
    private const int BATCH = 500;

    /**
     * What a record holds once it says nobody's: the one list, for what is erased and for what
     * arrives too late.
     *
     * @return array{user_id: null, visitor_id: string, ip_hash: string, user_agent: string}
     */
    public static function anonymousAttributes(): array
    {
        return ['user_id' => null, 'visitor_id' => (string) Str::uuid(), 'ip_hash' => '', 'user_agent' => ''];
    }

    public function ofAccount(string $userId): int
    {
        return $this->anonymize(CookieConsentModel::query()->where('user_id', $userId));
    }

    /**
     * Choices still tied to an account that is anonymized or gone: anonymized while the module was
     * off, or before it erased anything. A deactivated account keeps its own.
     */
    public function ofGoneAccounts(): int
    {
        return $this->anonymize(CookieConsentModel::query()
            ->whereNotNull('user_id')
            // No model: a scope that hid live accounts would take their choices away for good
            ->whereNotIn('user_id', DB::table('users')->whereNull('anonymized_at')->select('id')));
    }

    /**
     * In batches, always by id, so two runs at once take the rows in the same order. What is done
     * no longer has an account, so it is not found again.
     *
     * @param  Builder<CookieConsentModel>  $consents
     */
    private function anonymize(Builder $consents): int
    {
        $count = 0;

        do {
            $ids = DB::transaction(static function () use ($consents): array {
                $ids = (clone $consents)->orderBy('id')->limit(self::BATCH)->lockForUpdate()->pluck('id')->all();

                foreach ($ids as $id) {
                    // Past the model: its updated_at would be the same moment in every row of the
                    // account, and that of its anonymization, which ties them together again
                    CookieConsentModel::query()->whereKey($id)->toBase()->update(self::anonymousAttributes());
                }

                return $ids;
            });

            $count += count($ids);
        } while (count($ids) === self::BATCH);

        return $count;
    }
}
