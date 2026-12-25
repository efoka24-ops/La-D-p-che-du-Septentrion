<?php

declare(strict_types=1);

namespace App\Common\Auth;

use App\Common\Clock;
use App\Common\Config;
use App\Common\Rbac\RoleAssignment;
use App\Common\Rbac\RoleChangeRefused;
use App\Common\Rbac\Roles;
use PDO;

/**
 * Installation sans ligne de commande (T019) : /installation/{jeton} crée le directeur de la
 * publication et invite le premier rédacteur en chef. Le jeton (INSTALL_TOKEN, remis par TRU GROUP)
 * ne sert qu'une fois ; un nouveau jeton permet plus tard de changer de directeur de la publication.
 */
final class Installation
{
    public function __construct(
        private Config $config,
        private PDO $pdo,
        private Clock $clock,
        private Users $users,
        private Passwords $passwords,
        private RoleAssignment $roles,
        /** @var (\Closure(): mixed)|null crée les rubriques du lancement (US4) */
        private ?\Closure $seedSections = null,
    ) {
    }

    public function accepts(string $token): bool
    {
        $expected = $this->config->get('INSTALL_TOKEN');
        if (strlen($expected) < 12 || !hash_equals($expected, $token)) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT 1 FROM install_token_uses WHERE token_hash = ?');
        $stmt->execute([hash('sha256', $token)]);

        return $stmt->fetchColumn() === false;
    }

    public function needsChiefEditor(): bool
    {
        return $this->users->activeWithRole(Roles::RC) === [];
    }

    public function needsAdministrator(): bool
    {
        return $this->users->activeWithRole(Roles::ADMIN) === [];
    }

    public function replacesDirector(): bool
    {
        return $this->users->activeWithRole(Roles::DP) !== [];
    }

    /**
     * @param array<string, string> $form
     * @return array{backup_codes:list<string>, chief_editor_invited:?string, admin_invited:?string}
     */
    public function run(string $token, array $form, ?string $ip): array
    {
        if (!$this->accepts($token)) {
            throw new RoleChangeRefused('Ce lien d’installation a déjà servi.');
        }
        $f = fn (string $k) => trim((string) ($form[$k] ?? ''));

        $email = Users::normaliseEmail($f('dp_email'));
        $phone = Phone::normalise($f('dp_phone'));
        if ($f('dp_name') === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RoleChangeRefused('Indiquez le nom et l’adresse e-mail du directeur de la publication.');
        }
        if ($phone === null) {
            throw new RoleChangeRefused('Indiquez un numéro de téléphone valide pour le directeur de la publication (code SMS).');
        }
        if ($this->users->rowByEmail($email) !== null) {
            throw new RoleChangeRefused('Un compte existe déjà avec l’adresse du directeur de la publication.');
        }
        if (($weak = $this->passwords->weakness((string) ($form['dp_password'] ?? ''), (string) ($form['dp_password_confirm'] ?? ''))) !== null) {
            throw new RoleChangeRefused($weak);
        }
        $inviteChief = $this->needsChiefEditor();
        if ($inviteChief && ($f('rc_name') === '' || !filter_var($f('rc_email'), FILTER_VALIDATE_EMAIL))) {
            throw new RoleChangeRefused('Indiquez le nom et l’adresse e-mail du premier rédacteur en chef.');
        }
        if ($inviteChief && Users::normaliseEmail($f('rc_email')) === $email) {
            throw new RoleChangeRefused('Le rédacteur en chef et le directeur de la publication ont des comptes distincts.');
        }

        $inviteAdmin = $f('admin_email') !== '' && $this->users->activeWithRole(Roles::ADMIN) === [];
        if ($inviteAdmin) {
            $adminEmail = Users::normaliseEmail($f('admin_email'));
            if ($f('admin_name') === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RoleChangeRefused('Indiquez le nom et l’adresse e-mail de l’administrateur, ou laissez ces deux champs vides.');
            }
            if (in_array($adminEmail, [$email, Users::normaliseEmail($f('rc_email'))], true)) {
                throw new RoleChangeRefused('L’administrateur et les comptes de la rédaction ont des comptes distincts.');
            }
        }

        // Le jeton est consommé avant toute création : un double envoi du formulaire échoue ici
        try {
            $this->pdo->prepare('INSERT INTO install_token_uses (token_hash, action, used_at) VALUES (?, ?, ?)')
                ->execute([hash('sha256', $token), $this->replacesDirector() ? 'remplacement_directeur' : 'installation', $this->clock->stamp()]);
        } catch (\PDOException) {
            throw new RoleChangeRefused('Ce lien d’installation a déjà servi.');
        }

        $dp = $this->roles->installDirector($f('dp_name'), $email, $phone, $this->passwords->hash((string) $form['dp_password']), $ip);
        if ($this->seedSections) {
            ($this->seedSections)();
        }
        $invited = null;
        if ($inviteChief) {
            $this->roles->invite($dp['user_id'], $f('rc_email'), $f('rc_name'), $f('rc_phone') ?: null, Roles::RC, [], $ip);
            $invited = Users::normaliseEmail($f('rc_email'));
        }

        $admin = null;
        if ($inviteAdmin) {
            $this->roles->invite($dp['user_id'], $f('admin_email'), $f('admin_name'), $f('admin_phone') ?: null, Roles::ADMIN, [], $ip, installation: true);
            $admin = Users::normaliseEmail($f('admin_email'));
        }

        return ['backup_codes' => $dp['backup_codes'], 'chief_editor_invited' => $invited, 'admin_invited' => $admin];
    }
}
