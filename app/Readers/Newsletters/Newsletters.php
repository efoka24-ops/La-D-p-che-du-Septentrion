<?php

declare(strict_types=1);

namespace App\Readers\Newsletters;

use App\Common\Clock;
use App\Common\Mail\Mailer;
use App\Readers\Accounts\Readers;
use PDO;

/**
 * Inscrits aux lettres (T080, FR-011) : ouvert à tous, abonné ou non, sans compte. Rien ne part
 * avant la confirmation par e-mail ; le désabonnement est immédiat, par un lien signé, sans connexion.
 */
final class Newsletters
{
    public const MORNING = 'matin';
    public const CONFIRM_DAYS = 7;
    /** Pas plus d'un e-mail de confirmation par adresse dans ce délai (pas d'envoi en rafale à un tiers). */
    public const RESEND_MINUTES = 10;
    public const ALL_LISTS = 'toutes';

    public function __construct(private PDO $pdo, private Clock $clock, private Mailer $mailer, private string $appUrl, private string $appKey)
    {
        $this->appUrl = rtrim($appUrl, '/');
    }

    /**
     * Lettres proposées : la lettre du matin et une lettre par rubrique de premier niveau visible.
     *
     * @return list<array{code: string, kind: string, name: string, section_id: ?int}>
     */
    public function lists(string $lang): array
    {
        $en = $lang === 'en';
        $out = [['code' => self::MORNING, 'kind' => 'matin', 'name' => $en ? 'The morning briefing' : 'La lettre du matin', 'section_id' => null]];
        $column = $en ? 'name_en' : 'name_fr';
        foreach ($this->pdo->query("SELECT id, $column AS name FROM sections WHERE parent_id IS NULL AND visible = 1 ORDER BY menu_order, id")->fetchAll() as $s) {
            $out[] = ['code' => 'rubrique-' . $s['id'], 'kind' => 'rubrique', 'name' => (string) $s['name'], 'section_id' => (int) $s['id']];
        }

        return $out;
    }

    /** Identifiant de la lettre, créée à la demande pour une rubrique. */
    public function listId(string $code): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM newsletter_lists WHERE code = ?');
        $stmt->execute([$code]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }
        if (!preg_match('/^rubrique-([1-9][0-9]*)$/', $code, $m)) {
            return null;
        }
        $section = $this->pdo->prepare('SELECT id FROM sections WHERE id = ? AND parent_id IS NULL');
        $section->execute([(int) $m[1]]);
        if ($section->fetchColumn() === false) {
            return null;
        }
        $this->pdo->prepare("INSERT INTO newsletter_lists (code, kind, section_id, active) VALUES (?, 'rubrique', ?, 1)")->execute([$code, (int) $m[1]]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Inscription : même réponse que l'adresse soit connue ou non ; un e-mail de confirmation part
     * dans la langue choisie, au plus une fois toutes les 10 minutes.
     *
     * @param list<string> $codes
     */
    public function subscribe(string $email, string $lang, array $codes, bool $consent, ?int $readerId = null): void
    {
        $lang = $lang === 'en' ? 'en' : 'fr';
        $en = $lang === 'en';
        $email = mb_strtolower(trim($email));
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || $email !== Readers::plainLine($email, 190)) {
            throw new NewsletterRefused($en ? 'Enter a valid e-mail address.' : 'Saisissez une adresse e-mail valide.');
        }
        $available = array_column($this->lists($lang), 'code');
        $codes = array_values(array_intersect($available, array_map('strval', $codes)));
        if ($codes === []) {
            throw new NewsletterRefused($en ? 'Choose at least one newsletter.' : 'Choisissez au moins une lettre.');
        }
        if (!$consent) {
            throw new NewsletterRefused($en ? 'Please accept to receive these e-mails.' : 'Acceptez de recevoir ces e-mails pour vous inscrire.');
        }
        $now = $this->clock->stamp();
        $subscriber = $this->byEmail($email);
        if ($subscriber === null) {
            $this->pdo->prepare('INSERT INTO newsletter_subscribers (email, lang, reader_id, consent_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$email, $lang, $readerId, $now, $now, $now]);
            $subscriber = $this->byEmail($email);
        }
        \assert($subscriber !== null);
        $id = (int) $subscriber['id'];
        $pending = 0;
        foreach ($codes as $code) {
            $list = $this->listId($code);
            $exists = $this->pdo->prepare('SELECT confirmed_at FROM newsletter_subscriptions WHERE subscriber_id = ? AND list_id = ?');
            $exists->execute([$id, $list]);
            $row = $exists->fetch();
            if ($row === false) {
                $this->pdo->prepare('INSERT INTO newsletter_subscriptions (subscriber_id, list_id, created_at) VALUES (?, ?, ?)')->execute([$id, $list, $now]);
                $pending++;
            } elseif ($row['confirmed_at'] === null) {
                $pending++;
            }
        }
        if ($pending === 0) {
            return; // déjà inscrit et confirmé : rien à envoyer
        }
        $last = $subscriber['confirm_sent_at'];
        if ($last !== null && strtotime($now . ' UTC') - strtotime($last . ' UTC') < self::RESEND_MINUTES * 60) {
            return;
        }
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('UPDATE newsletter_subscribers SET confirm_token_hash = ?, confirm_sent_at = ?, consent_at = ?, updated_at = ? WHERE id = ?')
            ->execute([hash('sha256', $token), $now, $now, $now, $id]);
        $link = $this->appUrl . NewsletterUrls::to($lang, 'confirm') . '/' . $token;
        $this->mailer->send(
            $email,
            $en ? 'Confirm your newsletter subscription' : 'Confirmez votre inscription aux lettres',
            $en
                ? "Hello,\n\nTo start receiving our newsletters, confirm your subscription by opening this link (valid for 7 days):\n$link\n\nIf you did not ask for this, ignore this e-mail: nothing will be sent to you.\n\nLa Dépêche du Septentrion"
                : "Bonjour,\n\nPour recevoir nos lettres d'information, confirmez votre inscription en ouvrant ce lien (valable 7 jours) :\n$link\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez cet e-mail : rien ne vous sera envoyé.\n\nLa Dépêche du Septentrion",
        );
    }

    /** Lien de confirmation valide : les lettres demandées sont confirmées. @return array<string, mixed>|null */
    public function confirm(string $token): ?array
    {
        $subscriber = $this->byToken($token);
        if ($subscriber === null) {
            return null;
        }
        $now = $this->clock->stamp();
        $this->pdo->prepare('UPDATE newsletter_subscriptions SET confirmed_at = ? WHERE subscriber_id = ? AND confirmed_at IS NULL')->execute([$now, $subscriber['id']]);
        $this->pdo->prepare('UPDATE newsletter_subscribers SET confirmed_at = COALESCE(confirmed_at, ?), confirm_token_hash = NULL, updated_at = ? WHERE id = ?')->execute([$now, $now, $subscriber['id']]);

        return $subscriber;
    }

    /** Inscrit correspondant à un lien de confirmation encore valable. @return array<string, mixed>|null */
    public function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM newsletter_subscribers WHERE confirm_token_hash = ?');
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch();
        $limit = $this->clock->stamp($this->clock->now()->modify('-' . self::CONFIRM_DAYS . ' days'));

        return $row && $row['confirm_sent_at'] >= $limit ? $row : null;
    }

    /** Lien de désabonnement : identifiant et signature HMAC, rien n'est stocké. */
    public function unsubscribeToken(int $id, string $email): string
    {
        return $id . '.' . hash_hmac('sha256', "lettres|$id|" . mb_strtolower($email), $this->appKey);
    }

    public function unsubscribeUrl(int $id, string $email, string $lang, string $list): string
    {
        return $this->appUrl . NewsletterUrls::to($lang, 'unsubscribe') . '/' . $this->unsubscribeToken($id, $email) . '/' . $list;
    }

    /** Inscrit désigné par un lien de désabonnement authentique. @return array<string, mixed>|null */
    public function byUnsubscribeToken(string $token): ?array
    {
        if (!preg_match('/^([1-9][0-9]*)\.([a-f0-9]{64})$/', $token, $m)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM newsletter_subscribers WHERE id = ?');
        $stmt->execute([(int) $m[1]]);
        $row = $stmt->fetch();

        return $row && hash_equals($this->unsubscribeToken((int) $row['id'], (string) $row['email']), $token) ? $row : null;
    }

    /** Désabonnement immédiat d'une lettre ou de toutes ; l'inscrit sans lettre est effacé. */
    public function unsubscribe(string $token, string $list): bool
    {
        $subscriber = $this->byUnsubscribeToken($token);
        if ($subscriber === null) {
            return false;
        }
        $id = (int) $subscriber['id'];
        if ($list === self::ALL_LISTS) {
            $this->pdo->prepare('DELETE FROM newsletter_subscriptions WHERE subscriber_id = ?')->execute([$id]);
        } else {
            $this->pdo->prepare('DELETE FROM newsletter_subscriptions WHERE subscriber_id = ? AND list_id IN (SELECT id FROM newsletter_lists WHERE code = ?)')->execute([$id, $list]);
        }
        $left = $this->pdo->prepare('SELECT COUNT(*) FROM newsletter_subscriptions WHERE subscriber_id = ?');
        $left->execute([$id]);
        if ((int) $left->fetchColumn() === 0) {
            $this->pdo->prepare('DELETE FROM newsletter_deliveries WHERE subscriber_id = ? AND status = ?')->execute([$id, 'a_envoyer']);
            $this->pdo->prepare('DELETE FROM newsletter_subscribers WHERE id = ?')->execute([$id]);
        }

        return true;
    }

    /** Nom d'une lettre dans une langue. */
    public function listName(string $code, string $lang): string
    {
        foreach ($this->lists($lang) as $l) {
            if ($l['code'] === $code) {
                return $l['name'];
            }
        }

        return $lang === 'en' ? 'all our newsletters' : 'toutes nos lettres';
    }

    /** Inscrits confirmés par lettre, pour le back-office. @return array<string, int> */
    public function counts(): array
    {
        $rows = $this->pdo->query('SELECT l.code, COUNT(s.subscriber_id) AS n FROM newsletter_lists l LEFT JOIN newsletter_subscriptions s ON s.list_id = l.id AND s.confirmed_at IS NOT NULL GROUP BY l.code')->fetchAll();

        return array_column($rows, 'n', 'code');
    }

    /** @return array<string, mixed>|null */
    private function byEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM newsletter_subscribers WHERE email = ?');
        $stmt->execute([$email]);

        return $stmt->fetch() ?: null;
    }
}
