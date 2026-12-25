<?php

declare(strict_types=1);

namespace App\Integrations\Payments;

/**
 * Passerelle de paiement mobile money mutualisée (apisungku, au-dessus de pawaPay).
 * Une notification n'ouvre jamais un accès à elle seule : le statut est toujours relu par status().
 */
interface PaymentGateway
{
    public const ORANGE = 'ORANGE_CMR';
    public const MTN = 'MTN_MOMO_CMR';
    public const OPERATORS = [self::ORANGE => 'Orange Money', self::MTN => 'MTN Mobile Money'];

    /**
     * Demande de paiement à valider sur le téléphone du payeur (aucun prélèvement automatique).
     * Une même référence renvoie la même transaction : pas de double encaissement.
     *
     * @param string $phone numéro MSISDN, indicatif compris, sans + ni espace
     * @throws PaymentUnavailable
     */
    public function deposit(int $amount, string $phone, ?string $operator, string $reference, string $message): GatewayTransaction;

    /** @throws PaymentUnavailable */
    public function status(string $id): GatewayTransaction;

    /** Signature HMAC « sha256=… » sur « horodatage.corps », horodatage à 5 minutes près. */
    public function verifyNotification(string $body, string $timestamp, string $signature, int $now): bool;
}
