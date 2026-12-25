<?php

declare(strict_types=1);

namespace App\Integrations\Payments;

/** Passerelle injoignable ou réponse inattendue : l'opération sera reprise plus tard. */
final class PaymentUnavailable extends \RuntimeException
{
}
