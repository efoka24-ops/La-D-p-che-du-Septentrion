<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions;

/** Refus d'une opération d'abonnement ; le message est un code, traduit pour l'affichage. */
final class SubscriptionRefused extends \RuntimeException
{
    private const MESSAGES = [
        'trial_used' => ['L’essai gratuit a déjà été utilisé avec ce numéro.', 'The free trial has already been used with this number.'],
        'phone_unverified' => ['Vérifiez d’abord votre numéro de téléphone.', 'Please verify your phone number first.'],
        'already_subscribed' => ['Vous avez déjà un abonnement en cours.', 'You already have a current subscription.'],
        'plan_unavailable' => ['Cette formule ne se souscrit pas en ligne.', 'This plan cannot be taken out online.'],
        'period' => ['Choisissez le mois ou l’année.', 'Choose monthly or yearly.'],
        'operator' => ['Opérateur inconnu.', 'Unknown operator.'],
        'price_missing' => ['Le prix de cette formule n’est pas encore fixé.', 'The price of this plan has not been set yet.'],
        'gateway_unavailable' => ['Le service de paiement ne répond pas : réessayez dans un instant.', 'The payment service is not responding: try again shortly.'],
        'reader_unknown' => ['Aucun compte lecteur avec cette adresse.', 'No reader account with this address.'],
        'not_holder' => ['Seul le titulaire de l’abonnement peut faire cela.', 'Only the subscription holder can do this.'],
        'member_limit' => ['Votre formule ne permet pas d’autre compte.', 'Your plan allows no further account.'],
        'member_unknown' => ['Aucun compte lecteur avec cette adresse : la personne doit d’abord créer son compte.', 'No reader account with this address: the person must create an account first.'],
        'member_taken' => ['Ce compte a déjà un abonnement.', 'This account already has a subscription.'],
        'member_self' => ['Vous êtes déjà le titulaire.', 'You are already the holder.'],
        'forbidden' => ['Action réservée.', 'Not allowed.'],
        'proof_required' => ['Le justificatif du virement est obligatoire.', 'The transfer proof is required.'],
        'proof_type' => ['Justificatif en PDF, JPG, PNG ou WebP.', 'Proof must be a PDF, JPG, PNG or WebP file.'],
        'proof_size' => ['Le justificatif dépasse 5 Mo.', 'The proof exceeds 5 MB.'],
        'bank_reference' => ['Référence du virement manquante.', 'Missing transfer reference.'],
        'dates' => ['Période invalide.', 'Invalid period.'],
        'accounts' => ['Nombre de comptes invalide.', 'Invalid number of accounts.'],
        'payment_unknown' => ['Paiement introuvable.', 'Payment not found.'],
        'reason_required' => ['Indiquez le motif.', 'Please give the reason.'],
        'already_cancelled' => ['Déjà annulé.', 'Already cancelled.'],
        'plan_unknown' => ['Formule inconnue.', 'Unknown plan.'],
        'contract_price' => ['Le prix de l’Entreprise se fixe au contrat.', 'The Business price is set by contract.'],
        'effective_past' => ['La date d’effet ne peut pas être passée.', 'The effective date cannot be in the past.'],
        'amount' => ['Montant invalide.', 'Invalid amount.'],
        'price_unknown' => ['Proposition introuvable.', 'Proposal not found.'],
        'already_decided' => ['Cette proposition a déjà été tranchée.', 'This proposal has already been decided.'],
        'free_blocks' => ['Entre 0 et 20 paragraphes gratuits.', 'Between 0 and 20 free paragraphs.'],
        'nothing_to_cancel' => ['Aucun abonnement à résilier.', 'No subscription to cancel.'],
    ];

    public function messageIn(string $lang): string
    {
        $pair = self::MESSAGES[$this->getMessage()] ?? ['Opération refusée.', 'Operation refused.'];

        return $pair[$lang === 'en' ? 1 : 0];
    }
}
