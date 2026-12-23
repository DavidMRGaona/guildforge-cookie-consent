<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieCategoryModel;
use Modules\CookieConsent\Infrastructure\Persistence\Eloquent\Models\CookieConsentModel;

/**
 * The record of the cookie choices made with an account (cookie-consent#106). A visitor without one
 * is known by the browser alone, so an email has nothing here. Erasing leaves the choice without
 * anything that says whose it was (ConsentAnonymizer).
 */
final readonly class ConsentsPersonalDataSource implements PersonalDataSourceInterface
{
    public const string KEY = 'cookie-consent.consents';

    private const string PREFIX = 'cookie-consent::personal_data.consents.';

    public function __construct(
        private ConsentAnonymizer $anonymizer,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __(self::PREFIX.'label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __(self::PREFIX.'category'),
            __(self::PREFIX.'purpose'),
            PersonalDataLegalBasis::LegalObligation,
        )];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        if (! $subject->isAccount()) {
            return PersonalDataExportDTO::nothing();
        }

        $consents = CookieConsentModel::query()
            ->where('user_id', (string) $subject->userId())
            ->orderBy('consented_at')
            ->orderBy('id')
            ->get();

        if ($consents->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        /** @var array<string, string> $names */
        $names = CookieCategoryModel::query()->pluck('name', 'slug')->all();
        $data = [];
        $records = [];

        foreach ($consents as $consent) {
            $data[] = [
                'visitor_id' => $consent->visitor_id,
                'ip_hash' => $consent->ip_hash,
                'user_agent' => $consent->user_agent,
                'preferences' => $consent->preferences,
                'config_version' => $consent->config_version,
                'method' => $consent->consent_method->value,
                'consented_at' => $this->timezone->iso($consent->consented_at),
                'expires_at' => $this->timezone->iso($consent->expires_at),
            ];
            $records[] = new PersonalDataRecordDTO(
                __(self::PREFIX.'record', ['date' => $this->timezone->format($consent->consented_at)]),
                $this->fields($consent, $names),
            );
        }

        return new PersonalDataExportDTO(['consents' => $data], $records);
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        if (! $subject->isAccount() || $this->anonymizer->ofAccount((string) $subject->userId()) === 0) {
            return PersonalDataErasureDTO::erased();
        }

        return PersonalDataErasureDTO::anonymized();
    }

    /**
     * @param  array<string, string>  $names  category name by slug
     * @return array<string, string>
     */
    private function fields(CookieConsentModel $consent, array $names): array
    {
        $accepted = [];
        $rejected = [];

        foreach ($consent->preferences as $slug => $yes) {
            $name = $names[$slug] ?? __(self::PREFIX.'removed_category');
            $yes ? $accepted[] = $name : $rejected[] = $name;
        }

        return array_filter([
            __(self::PREFIX.'fields.accepted') => implode(', ', $accepted),
            __(self::PREFIX.'fields.rejected') => implode(', ', $rejected),
            __(self::PREFIX.'fields.method') => $consent->consent_method->getLabel(),
            __(self::PREFIX.'fields.browser') => $consent->user_agent,
            __(self::PREFIX.'fields.expires_at') => $this->timezone->format($consent->expires_at),
        ], static fn (string $value): bool => $value !== '');
    }
}
