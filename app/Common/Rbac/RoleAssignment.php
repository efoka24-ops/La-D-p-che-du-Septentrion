<?php

declare(strict_types=1);

namespace App\Common\Rbac;

use App\Common\Audit\AuditLog;
use App\Common\Auth\BackupCodes;
use App\Common\Auth\CurrentUser;
use App\Common\Auth\Passwords;
use App\Common\Auth\Phone;
use App\Common\Auth\Users;
use App\Common\Clock;
use App\Common\Mail\Mailer;
use PDO;

/**
 * Seul point d'écriture des rôles, des rubriques autorisées et du statut des comptes (T019, plan point 14).
 *
 *  - Le rédacteur en chef et le directeur de la publication attribuent les rôles de la rédaction.
 *  - Seul le directeur de la publication nomme ou retire un rédacteur en chef.
 *  - L'administrateur attribue seulement Administrateur et Commercial.
 *  - Le rôle de directeur de la publication ne vient que de l'installation ; un seul compte actif le porte.
 *  - Un rôle de la rédaction ne se cumule pas avec Administrateur ou Commercial.
 *  - Le dernier rédacteur en chef actif ne perd ni son rôle ni son accès.
 *  - Tout changement est audité ; ceux qui touchent la rédaction sont envoyés par e-mail
 *    aux rédacteurs en chef actifs et au directeur de la publication.
 */
final class RoleAssignment
{
    public const INVITATION_TTL = '+72 hours';

    public function __construct(
        private PDO $pdo,
        private Users $users,
        private AuditLog $audit,
        private Mailer $mailer,
        private Clock $clock,
        private Passwords $passwords,
        private BackupCodes $backupCodes,
        private string $appUrl,
    ) {
    }

    /** Rôles que ce compte peut attribuer ou retirer, dans l'ordre d'affichage. @return list<string> */
    public function grantableRoles(int|CurrentUser $actor): array
    {
        $actor = $this->actor($actor);

        return array_values(array_filter(Roles::ALL, fn (string $role) => $this->mayChange($actor, $role)));
    }

    /** @param list<string> $roles rôles voulus pour le compte (remplacent les actuels) */
    public function setRoles(int|CurrentUser $actor, int $targetId, array $roles, ?string $ip = null): void
    {
        $actor = $this->actor($actor);
        $target = $this->target($targetId);
        $wanted = Roles::sort(array_values(array_unique($roles)));
        if (count($wanted) !== count(array_unique($roles))) {
            throw new RoleChangeRefused('Rôle inconnu.');
        }
        $current = $target->roles;
        $added = array_values(array_diff($wanted, $current));
        $removed = array_values(array_diff($current, $wanted));
        if ($added === [] && $removed === []) {
            return;
        }
        if ($actor->id === $target->id) {
            throw new RoleChangeRefused('Vous ne pouvez pas modifier vos propres rôles.');
        }
        foreach ([...$added, ...$removed] as $role) {
            if ($role === Roles::DP) {
                throw new RoleChangeRefused('Le rôle de directeur de la publication ne s’attribue que par l’installation.');
            }
            if (!$this->mayChange($actor, $role)) {
                throw new RoleChangeRefused(match (true) {
                    $role === Roles::RC => 'Seul le directeur de la publication nomme ou retire un rédacteur en chef.',
                    in_array($role, Roles::NEWSROOM, true) => 'Seuls le rédacteur en chef et le directeur de la publication attribuent les rôles de la rédaction.',
                    default => 'Seul l’administrateur attribue les rôles Administrateur et Commercial.',
                });
            }
        }
        $this->refuseCombination($wanted);
        if (in_array(Roles::RC, $removed, true) && $target->isActive() && $this->isLastChiefEditor($target->id)) {
            throw new RoleChangeRefused('C’est le dernier rédacteur en chef actif : nommez-en un autre avant de lui retirer ce rôle.');
        }

        $this->pdo->beginTransaction();
        try {
            $delete = $this->pdo->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = (SELECT id FROM roles WHERE code = ?)');
            foreach ($removed as $role) {
                $delete->execute([$target->id, $role]);
            }
            foreach ($added as $role) {
                $this->grant($target->id, $role, $actor->id);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $newsroom = Roles::isNewsroom([...$added, ...$removed]);
        $this->audit->record($actor->id, $newsroom ? AuditLog::EDITORIAL : AuditLog::ADMINISTRATION, 'roles.modifies', 'user', $target->id, ['roles'], $ip);
        if ($newsroom || Roles::isNewsroom($current)) {
            $this->notifyNewsroom(
                "Rôles modifiés : {$target->name}",
                sprintf(
                    "%s a modifié les rôles de %s.\nAvant : %s\nAprès : %s",
                    $actor->name,
                    $target->name,
                    $this->labels($current),
                    $this->labels($wanted),
                ),
            );
        }
    }

    /** @param list<int> $sectionIds */
    public function setSections(int|CurrentUser $actor, int $targetId, array $sectionIds, ?string $ip = null): void
    {
        $actor = $this->actor($actor);
        $target = $this->target($targetId);
        if (!$actor->has(Roles::RC) && !$actor->has(Roles::DP)) {
            throw new RoleChangeRefused('Seuls le rédacteur en chef et le directeur de la publication attribuent les rubriques.');
        }
        if (!Roles::isNewsroom($target->roles)) {
            throw new RoleChangeRefused('Les rubriques ne concernent que les comptes de la rédaction.');
        }
        $ids = array_values(array_unique(array_map('intval', $sectionIds)));
        sort($ids);
        if ($ids !== []) {
            $marks = implode(', ', array_fill(0, count($ids), '?'));
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM sections WHERE id IN ($marks)");
            $stmt->execute($ids);
            if ((int) $stmt->fetchColumn() !== count($ids)) {
                throw new RoleChangeRefused('Rubrique inconnue.');
            }
        }
        if ($ids === $target->sectionIds) {
            return;
        }
        $this->pdo->beginTransaction();
        $this->pdo->prepare('DELETE FROM user_sections WHERE user_id = ?')->execute([$target->id]);
        $insert = $this->pdo->prepare('INSERT INTO user_sections (user_id, section_id) VALUES (?, ?)');
        foreach ($ids as $id) {
            $insert->execute([$target->id, $id]);
        }
        $this->pdo->commit();

        $this->audit->record($actor->id, AuditLog::EDITORIAL, 'rubriques.modifiees', 'user', $target->id, ['rubriques'], $ip);
        $this->notifyNewsroom("Rubriques modifiées : {$target->name}", "{$actor->name} a modifié les rubriques autorisées de {$target->name}.");
    }

    public function suspend(int|CurrentUser $actor, int $targetId, ?string $ip = null): void
    {
        $this->changeStatus($this->actor($actor), $this->target($targetId), 'suspended', $ip);
    }

    public function reactivate(int|CurrentUser $actor, int $targetId, ?string $ip = null): void
    {
        $this->changeStatus($this->actor($actor), $this->target($targetId), 'active', $ip);
    }

    /**
     * Invitation valable 72 h. Le lien est envoyé par e-mail à la personne invitée.
     *
     * @param list<int> $sectionIds
     * @return string jeton en clair (le lien), dont seule l'empreinte est gardée
     */
    public function invite(int|CurrentUser $actor, string $email, string $name, ?string $phone, string $role, array $sectionIds, ?string $ip = null, bool $installation = false): string
    {
        $actor = $this->actor($actor);
        $email = Users::normaliseEmail($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RoleChangeRefused('Adresse e-mail invalide.');
        }
        if (trim($name) === '') {
            throw new RoleChangeRefused('Le nom est obligatoire.');
        }
        if (!in_array($role, Roles::ALL, true) || $role === Roles::DP) {
            throw new RoleChangeRefused('Rôle impossible à attribuer par invitation.');
        }
        // Seule exception : l'installation invite le premier administrateur, tant qu'il n'y en a aucun
        $firstAdmin = $installation && $role === Roles::ADMIN && $this->users->activeWithRole(Roles::ADMIN) === [];
        if (!$firstAdmin && !$this->mayChange($actor, $role)) {
            throw new RoleChangeRefused('Vous ne pouvez pas inviter un compte avec ce rôle.');
        }
        if ($this->users->rowByEmail($email) !== null) {
            throw new RoleChangeRefused('Un compte existe déjà avec cette adresse : modifiez ses rôles plutôt que de l’inviter.');
        }
        $phone = $phone !== null && trim($phone) !== '' ? Phone::normalise($phone) : null;

        $token = bin2hex(random_bytes(24));
        // Une seule invitation ouverte par adresse
        $this->pdo->prepare('UPDATE invitations SET expires_at = ? WHERE email = ? AND used_at IS NULL AND expires_at > ?')
            ->execute([$this->clock->stamp(), $email, $this->clock->stamp()]);
        $this->pdo->prepare(
            'INSERT INTO invitations (email, name, phone, role_code, section_ids, token_hash, expires_at, invited_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $email,
            trim($name),
            $phone,
            $role,
            json_encode(array_values(array_map('intval', $sectionIds))),
            hash('sha256', $token),
            $this->clock->stamp($this->clock->now()->modify(self::INVITATION_TTL)),
            $actor->id,
            $this->clock->stamp(),
        ]);
        $this->audit->record($actor->id, Roles::isNewsroom([$role]) ? AuditLog::EDITORIAL : AuditLog::ADMINISTRATION, 'invitation.envoyee', 'invitation', null, ['email', 'role'], $ip);

        $link = rtrim($this->appUrl, '/') . '/redaction/invitation/' . $token;
        $this->mailer->send($email, 'Votre accès au back-office de La Dépêche du Septentrion', sprintf(
            "Bonjour %s,\n\n%s vous invite à rejoindre le back-office de La Dépêche du Septentrion comme %s.\n\nChoisissez votre mot de passe ici (lien valable 72 heures) :\n%s\n\nSi vous n'attendiez pas cette invitation, ignorez ce message.",
            trim($name),
            $actor->name,
            Roles::LABELS[$role],
            $link,
        ));

        return $token;
    }

    /** @return array<string, mixed>|null invitation correspondant au jeton (même expirée ou utilisée) */
    public function findInvitation(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM invitations WHERE token_hash = ?');
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['expired'] = $row['expires_at'] <= $this->clock->stamp();
        $row['needs_phone'] = Roles::needsSmsCode([$row['role_code']]);

        return $row;
    }

    /**
     * Active le compte invité. Renvoie les codes de secours si le rôle exige le code SMS.
     *
     * @return array{user_id:int, backup_codes:list<string>|null}
     */
    public function acceptInvitation(string $token, string $password, string $confirm, ?string $phone, ?string $ip = null): array
    {
        $invitation = $this->findInvitation($token);
        if ($invitation === null || $invitation['used_at'] !== null || $invitation['expired']) {
            throw new RoleChangeRefused('Cette invitation a expiré ou a déjà servi. Demandez-en une nouvelle.');
        }
        if (($weak = $this->passwords->weakness($password, $confirm)) !== null) {
            throw new RoleChangeRefused($weak);
        }
        $phone = $phone !== null && trim($phone) !== '' ? Phone::normalise($phone) : $invitation['phone'];
        if ($invitation['needs_phone'] && $phone === null) {
            throw new RoleChangeRefused('Indiquez un numéro de téléphone valide : il reçoit le code de connexion par SMS.');
        }
        if ($this->users->rowByEmail($invitation['email']) !== null) {
            throw new RoleChangeRefused('Un compte existe déjà avec cette adresse.');
        }
        $inviter = $this->users->current((int) $invitation['invited_by']);
        $role = (string) $invitation['role_code'];
        // Premier administrateur : invité par le DP lors de l'installation (seul chemin possible, voir invite()) ;
        // valable tant qu'aucun administrateur n'est actif.
        $firstAdmin = $inviter !== null && $role === Roles::ADMIN && $inviter->has(Roles::DP) && $this->users->activeWithRole(Roles::ADMIN) === [];
        if ($inviter === null || !$inviter->isActive() || (!$firstAdmin && !$this->mayChange($inviter, $role))) {
            throw new RoleChangeRefused('La personne qui vous a invité ne peut plus attribuer ce rôle. Demandez une nouvelle invitation.');
        }

        $this->pdo->beginTransaction();
        try {
            $userId = $this->users->create((string) $invitation['name'], (string) $invitation['email'], $phone, $this->passwords->hash($password));
            $this->grant($userId, $role, $inviter->id);
            $insert = $this->pdo->prepare('INSERT INTO user_sections (user_id, section_id) SELECT ?, id FROM sections WHERE id = ?');
            foreach ((array) json_decode((string) $invitation['section_ids'], true) as $section) {
                $insert->execute([$userId, (int) $section]);
            }
            $this->pdo->prepare('UPDATE invitations SET used_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $invitation['id']]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $newsroom = Roles::isNewsroom([$role]);
        $this->audit->record($userId, $newsroom ? AuditLog::EDITORIAL : AuditLog::ADMINISTRATION, 'compte.active', 'user', $userId, ['statut', 'roles'], $ip);
        if ($newsroom) {
            $this->notifyNewsroom("Nouveau membre : {$invitation['name']}", "{$invitation['name']} a activé son compte comme " . Roles::LABELS[$role] . " (invitation de {$inviter->name}).");
        }

        return ['user_id' => $userId, 'backup_codes' => Roles::needsSmsCode([$role]) ? $this->backupCodes->generate($userId) : null];
    }

    /**
     * Installation : crée le directeur de la publication. Un directeur déjà en place perd son rôle
     * et son accès (un seul compte actif). Réservé à Installation, qui vérifie le jeton.
     *
     * @return array{user_id:int, backup_codes:list<string>}
     */
    public function installDirector(string $name, string $email, string $phone, string $passwordHash, ?string $ip = null): array
    {
        $previous = $this->users->activeWithRole(Roles::DP);
        $toWarn = array_column([...$this->users->activeWithRole(Roles::RC), ...$previous], 'email');

        $this->pdo->beginTransaction();
        try {
            foreach ($previous as $old) {
                $this->pdo->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = (SELECT id FROM roles WHERE code = ?)')->execute([$old['id'], Roles::DP]);
                $this->users->update($old['id'], ['status' => 'suspended']);
            }
            $userId = $this->users->create($name, $email, $phone, $passwordHash);
            $this->grant($userId, Roles::DP, null);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->audit->record($userId, AuditLog::ADMINISTRATION, $previous === [] ? 'installation.directeur' : 'installation.directeur_remplace', 'user', $userId, ['roles'], $ip);
        $this->send(array_unique($toWarn), 'Nouveau directeur de la publication', "$name est désormais directeur de la publication de La Dépêche du Septentrion (installation par jeton TRU GROUP).");

        return ['user_id' => $userId, 'backup_codes' => $this->backupCodes->generate($userId)];
    }

    // --- règles ---

    private function mayChange(CurrentUser $actor, string $role): bool
    {
        if (!$actor->isActive()) {
            return false;
        }

        return match (true) {
            $role === Roles::DP => false,
            $role === Roles::RC => $actor->has(Roles::DP),
            in_array($role, Roles::NEWSROOM, true) => $actor->has(Roles::RC) || $actor->has(Roles::DP),
            in_array($role, Roles::OUTSIDE_NEWSROOM, true) => $actor->has(Roles::ADMIN),
            default => false,
        };
    }

    /** @param list<string> $roles */
    private function refuseCombination(array $roles): void
    {
        if (Roles::isNewsroom($roles) && array_intersect($roles, Roles::OUTSIDE_NEWSROOM) !== []) {
            throw new RoleChangeRefused('Un rôle de la rédaction ne se cumule pas avec Administrateur ou Commercial.');
        }
    }

    private function changeStatus(CurrentUser $actor, CurrentUser $target, string $status, ?string $ip): void
    {
        if ($target->status === $status) {
            return;
        }
        if ($actor->id === $target->id) {
            throw new RoleChangeRefused('Vous ne pouvez pas changer le statut de votre propre compte.');
        }
        if ($target->has(Roles::DP)) {
            throw new RoleChangeRefused('Le directeur de la publication ne se suspend pas ici : son remplacement passe par un jeton d’installation remis par TRU GROUP.');
        }
        $allowed = match (true) {
            $actor->has(Roles::ADMIN), $actor->has(Roles::DP) => true,
            // Le rédacteur en chef gère les comptes de la rédaction, sauf les autres rédacteurs en chef
            $actor->has(Roles::RC) => Roles::isNewsroom($target->roles) && !$target->has(Roles::RC)
                && array_intersect($target->roles, Roles::OUTSIDE_NEWSROOM) === [],
            default => false,
        };
        if (!$allowed || !$actor->isActive()) {
            throw new RoleChangeRefused('Vous ne pouvez pas changer le statut de ce compte.');
        }
        if ($status === 'suspended' && $target->has(Roles::RC) && $this->isLastChiefEditor($target->id)) {
            throw new RoleChangeRefused('C’est le dernier rédacteur en chef actif : il ne peut pas être suspendu.');
        }

        $this->users->update($target->id, ['status' => $status]);
        $action = $status === 'suspended' ? 'compte.suspendu' : 'compte.reactive';
        $newsroomTarget = Roles::isNewsroom($target->roles);
        $domain = $newsroomTarget && !$actor->has(Roles::ADMIN) ? AuditLog::EDITORIAL : AuditLog::ADMINISTRATION;
        $this->audit->record($actor->id, $domain, $action, 'user', $target->id, ['statut'], $ip);
        if ($newsroomTarget) {
            $verb = $status === 'suspended' ? 'suspendu' : 'réactivé';
            $this->notifyNewsroom("Compte $verb : {$target->name}", "{$actor->name} a $verb le compte de {$target->name} (" . $this->labels($target->roles) . ').');
        }
    }

    private function isLastChiefEditor(int $userId): bool
    {
        $active = array_column($this->users->activeWithRole(Roles::RC), 'id');

        return $active === [$userId];
    }

    private function grant(int $userId, string $role, ?int $by): void
    {
        $this->pdo->prepare('INSERT INTO user_roles (user_id, role_id, granted_by, granted_at) SELECT ?, id, ?, ? FROM roles WHERE code = ?')
            ->execute([$userId, $by, $this->clock->stamp(), $role]);
    }

    private function notifyNewsroom(string $subject, string $body): void
    {
        $to = array_column([...$this->users->activeWithRole(Roles::RC), ...$this->users->activeWithRole(Roles::DP)], 'email');
        $this->send(array_unique($to), $subject, $body);
    }

    /** @param array<string> $recipients */
    private function send(array $recipients, string $subject, string $body): void
    {
        foreach ($recipients as $email) {
            $this->mailer->send($email, "[Back-office] $subject", $body . "\n\nCe message est envoyé à chaque changement qui touche la rédaction.");
        }
    }

    /** @param list<string> $roles */
    private function labels(array $roles): string
    {
        return $roles === [] ? 'aucun rôle' : implode(', ', array_map(fn (string $r) => Roles::LABELS[$r] ?? $r, Roles::sort($roles)));
    }

    private function actor(int|CurrentUser $actor): CurrentUser
    {
        if ($actor instanceof CurrentUser) {
            return $actor;
        }

        return $this->users->current($actor) ?? throw new RoleChangeRefused('Compte inconnu.');
    }

    private function target(int $id): CurrentUser
    {
        return $this->users->current($id) ?? throw new RoleChangeRefused('Compte introuvable.');
    }
}
