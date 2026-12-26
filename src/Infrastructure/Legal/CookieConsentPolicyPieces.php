<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Infrastructure\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * What the privacy policy says about the cookie choices (cookie-consent#126). In Spanish and written here, as the policy is
 * only put together in Spanish. It has no dependencies: the core also asks for it while the module is off.
 *
 * Every choice is a row of its own that counts from the day it expires, also when another one replaces it
 * (CleanConsentsCommand), and an erasure leaves it with nobody (ConsentAnonymizer). Whoever changes either goes
 * over these texts too.
 */
final class CookieConsentPolicyPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'cookie-consent.choice',
                title: 'Elección sobre las cookies',
                data: 'Su elección sobre las cookies, las acepte o las rechace, y cuándo la hizo, que guardamos junto con un identificador de visitante, su cuenta si tiene la sesión iniciada, los datos de su navegador y una huella de su dirección IP que por sí sola no permite recuperarla, para poder demostrar qué eligió.',
                legalBasis: 'Cumplimiento de obligaciones legales, como poder demostrar su consentimiento (art. 6.1.c y art. 7.1 RGPD).',
                legalBases: [PersonalDataLegalBasis::LegalObligation],
                mandatory: 'No. Puede rechazar las cookies que no sean necesarias.',
                retention: 'Cada elección se guarda hasta que caduca, aunque antes la cambie por otra, y después durante {{plazo_cookies}}. Al anonimizar la cuenta, de las elecciones que hizo con la sesión iniciada queda qué eligió y cuándo, como prueba, sin nada que diga de quién son. Las que hizo sin iniciarla no están unidas a su cuenta y se borran cuando cumplen su plazo. Véase nuestra política de cookies.',
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Registro de su elección sobre las cookies:</strong> Hasta que cada elección caduca, aunque antes la cambie por otra, y después durante {{plazo_cookies}}.'),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::NavigationData, 'su elección sobre las cookies'),
        ];
    }
}
