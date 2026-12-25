<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Audit\AuditLog;
use App\Common\Rbac\RoleAssignment;
use App\Common\Rbac\RoleChangeRefused;
use Tests\Support\AppTestCase;

/** US6, scénarios 8 à 13 : attribution des rôles et journal d'audit (T014). */
final class RoleAssignmentTest extends AppTestCase
{
    private RoleAssignment $assign;
    private int $dp;
    private int $rc;
    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dp = $this->makeUser(['directeur_publication'], 'dp@exemple.test');
        $this->rc = $this->makeUser(['redacteur_en_chef'], 'rc@exemple.test');
        $this->admin = $this->makeUser(['administrateur'], 'admin@exemple.test');
        $this->assign = $this->service(RoleAssignment::class);
    }

    private function refused(callable $change, string $why = ''): void
    {
        try {
            $change();
            self::fail('changement refusé attendu' . ($why ? " : $why" : ''));
        } catch (RoleChangeRefused) {
            self::addToAssertionCount(1);
        }
    }

    // Scénario 10

    public function testChiefEditorAndDirectorAssignNewsroomRoles(): void
    {
        $j = $this->makeUser(['journaliste']);

        $this->assign->setRoles($this->rc, $j, ['journaliste', 'moderateur']);
        self::assertSame(['journaliste', 'moderateur'], $this->rolesOf($j));
        $this->assign->setRoles($this->dp, $j, ['secretaire_redaction']);
        self::assertSame(['secretaire_redaction'], $this->rolesOf($j));

        $row = $this->audit('roles.modifies')[0];
        self::assertSame('editorial', $row['domain']);
        self::assertSame((string) $j, (string) $row['entity_id']);
        self::assertSame(['roles'], json_decode($row['fields'], true));
    }

    public function testOnlyTheDirectorNamesOrRemovesAChiefEditor(): void
    {
        $j = $this->makeUser(['journaliste']);
        $this->refused(fn () => $this->assign->setRoles($this->rc, $j, ['redacteur_en_chef']), 'le RC ne nomme pas un RC');

        $this->assign->setRoles($this->dp, $j, ['redacteur_en_chef']);
        self::assertSame(['redacteur_en_chef'], $this->rolesOf($j));

        $this->refused(fn () => $this->assign->setRoles($this->rc, $j, ['journaliste']), 'le RC ne retire pas un RC');
        $this->assign->setRoles($this->dp, $j, ['journaliste']);
        self::assertSame(['journaliste'], $this->rolesOf($j));
    }

    public function testDirectorRoleComesOnlyFromInstallation(): void
    {
        $j = $this->makeUser(['journaliste']);
        foreach ([$this->dp, $this->rc, $this->admin] as $actor) {
            $this->refused(fn () => $this->assign->setRoles($actor, $j, ['directeur_publication']));
        }
        $this->refused(fn () => $this->assign->setRoles($this->rc, $this->dp, ['journaliste']), 'le DP ne perd pas son rôle ainsi');
    }

    public function testLastActiveChiefEditorIsProtected(): void
    {
        $this->refused(fn () => $this->assign->setRoles($this->dp, $this->rc, ['journaliste']));
        $this->refused(fn () => $this->assign->suspend($this->dp, $this->rc));
        $this->refused(fn () => $this->assign->suspend($this->admin, $this->rc));

        $second = $this->makeUser(['redacteur_en_chef']);
        $this->assign->setRoles($this->dp, $this->rc, ['journaliste']);
        self::assertSame(['journaliste'], $this->rolesOf($this->rc));
        $this->refused(fn () => $this->assign->suspend($this->admin, $second));
    }

    // Scénario 11

    public function testAdministratorAssignsOnlyAdministratorAndCommercial(): void
    {
        $j = $this->makeUser(['journaliste']);
        $this->refused(fn () => $this->assign->setRoles($this->admin, $j, ['secretaire_redaction']));
        $this->refused(fn () => $this->assign->setRoles($this->admin, $this->admin, ['administrateur', 'journaliste']), 'pas pour lui-même');

        $fresh = $this->makeUser([]);
        $this->assign->setRoles($this->admin, $fresh, ['commercial']);
        self::assertSame(['commercial'], $this->rolesOf($fresh));
        self::assertSame('administration', $this->audit('roles.modifies')[0]['domain']);

        $this->refused(fn () => $this->assign->setRoles($this->rc, $fresh, ['administrateur']), 'le RC ne touche pas aux rôles hors rédaction');
        $this->refused(fn () => $this->assign->setRoles($this->dp, $fresh, ['administrateur']));
    }

    public function testAdministratorSuspendsAndReactivatesButNeverTheDirector(): void
    {
        $j = $this->makeUser(['journaliste']);
        $this->assign->suspend($this->admin, $j);
        self::assertSame('suspended', $this->pdo->query("SELECT status FROM users WHERE id = $j")->fetchColumn());
        $this->assign->reactivate($this->admin, $j);
        self::assertSame('active', $this->pdo->query("SELECT status FROM users WHERE id = $j")->fetchColumn());

        $this->refused(fn () => $this->assign->suspend($this->admin, $this->dp));
        $this->refused(fn () => $this->assign->suspend($this->admin, $this->admin), 'pas soi-même');
    }

    public function testJournalistCannotChangeRoles(): void
    {
        $j = $this->makeUser(['journaliste']);
        $other = $this->makeUser(['contributeur']);
        $this->refused(fn () => $this->assign->setRoles($j, $other, ['journaliste']));
        $this->refused(fn () => $this->assign->suspend($j, $other));
        $this->refused(fn () => $this->assign->invite($j, 'x@exemple.test', 'X', null, 'contributeur', []));
    }

    // Scénario 12 : pas de cumul

    public function testNewsroomRoleNeverCombinesWithAdministratorOrCommercial(): void
    {
        $j = $this->makeUser(['journaliste']);
        $c = $this->makeUser(['commercial'], 'commercial@exemple.test');
        $this->refused(fn () => $this->assign->setRoles($this->admin, $j, ['commercial']), 'journaliste + commercial');
        $this->refused(fn () => $this->assign->setRoles($this->rc, $c, ['journaliste']), 'commercial + journaliste');
        $this->refused(fn () => $this->assign->setRoles($this->rc, $j, ['journaliste', 'commercial']));
        $this->refused(fn () => $this->assign->invite($this->rc, 'commercial@exemple.test', 'Déjà là', null, 'journaliste', []), 'invitation pour un compte existant');
    }

    // Scénario 13 : le RC et le DP sont prévenus

    public function testNewsroomIsWarnedOfEveryNewsroomChange(): void
    {
        $j = $this->makeUser(['journaliste']);

        $this->assign->suspend($this->admin, $j);
        self::assertSame(['dp@exemple.test', 'rc@exemple.test'], $this->mailer->recipients());

        $this->mailer->messages = [];
        $this->assign->reactivate($this->admin, $j);
        $this->assign->setRoles($this->rc, $j, ['contributeur']);
        self::assertSame(['dp@exemple.test', 'rc@exemple.test'], $this->mailer->recipients());

        $this->mailer->messages = [];
        $this->assign->setRoles($this->admin, $this->makeUser([]), ['commercial']);
        self::assertSame([], $this->mailer->recipients(), 'un changement hors rédaction ne les concerne pas');
    }

    public function testSectionsAreSetByNewsroomLeadersOnly(): void
    {
        $s = $this->makeSection('Économie', 'Economy');
        $j = $this->makeUser(['journaliste']);

        $this->assign->setSections($this->rc, $j, [$s]);
        self::assertSame([$s], array_map('intval', $this->pdo->query("SELECT section_id FROM user_sections WHERE user_id = $j")->fetchAll(\PDO::FETCH_COLUMN)));
        self::assertSame(['rubriques'], json_decode($this->audit('rubriques.modifiees')[0]['fields'], true));
        $this->refused(fn () => $this->assign->setSections($this->admin, $j, []));
    }

    public function testGrantableRolesFollowTheRules(): void
    {
        self::assertSame(['administrateur', 'commercial'], $this->assign->grantableRoles($this->admin));
        self::assertSame(['secretaire_redaction', 'journaliste', 'contributeur', 'moderateur'], $this->assign->grantableRoles($this->rc));
        self::assertSame(['redacteur_en_chef', 'secretaire_redaction', 'journaliste', 'contributeur', 'moderateur'], $this->assign->grantableRoles($this->dp));
    }

    // Scénarios 8 et 9 : audit

    public function testAuditKeepsFieldNamesOnlyAndIsFilteredByRole(): void
    {
        $audit = $this->service(AuditLog::class);
        $audit->record($this->rc, 'editorial', 'article.modifie', 'article', '12', ['titre', 'corps']);
        $audit->record($this->admin, 'administration', 'compte.suspendu', 'user', '3', ['statut']);
        $audit->record($this->admin, 'connexion', 'connexion.reussie');
        $audit->record(null, 'abonnement', 'paiement.confirme', 'payment', '9', ['statut']);

        $domains = fn (int $user) => array_values(array_unique(array_column($audit->visibleTo($this->service(\App\Common\Auth\Users::class)->current($user)), 'domain')));
        self::assertEqualsCanonicalizing(['administration', 'connexion'], $domains($this->admin));
        self::assertSame(['editorial'], $domains($this->rc));
        self::assertEqualsCanonicalizing(['editorial', 'administration', 'connexion', 'abonnement'], $domains($this->dp));
        self::assertSame(['abonnement'], $domains($this->makeUser(['commercial'])));
        self::assertSame([], $domains($this->makeUser(['journaliste'])));

        self::assertFalse(method_exists($audit, 'update'));
        self::assertFalse(method_exists($audit, 'delete'));
    }

    public function testAuditScreenIsFiltered(): void
    {
        $audit = $this->service(AuditLog::class);
        $audit->record($this->rc, 'editorial', 'article.publie', 'article', '12', ['statut']);
        $audit->record($this->admin, 'administration', 'compte.suspendu', 'user', '3', ['statut']);

        $this->loginAs($this->admin);
        $page = $this->body($this->get('/redaction/audit'));
        self::assertStringContainsString('compte.suspendu', $page);
        self::assertStringNotContainsString('article.publie', $page);

        $this->loginAs($this->makeUser(['journaliste']));
        self::assertSame(403, $this->get('/redaction/audit')->getStatusCode());
    }

    // Écran Utilisateurs et rôles (T021)

    public function testUsersScreenAppliesTheRules(): void
    {
        $j = $this->makeUser(['journaliste'], 'plume@exemple.test');

        $this->loginAs($this->admin);
        $page = $this->body($this->get('/redaction/utilisateurs'));
        self::assertStringContainsString('plume@exemple.test', $page);
        self::assertStringContainsString('ne se cumule pas', $page);
        $refused = $this->submit("/redaction/utilisateurs/$j/roles", ['roles' => ['secretaire_redaction']]);
        self::assertRedirect('/redaction/utilisateurs', $refused);
        self::assertSame(['journaliste'], $this->rolesOf($j));

        $this->loginAs($this->rc);
        self::assertRedirect('/redaction/utilisateurs', $this->submit("/redaction/utilisateurs/$j/roles", ['roles' => ['secretaire_redaction']]));
        self::assertSame(['secretaire_redaction'], $this->rolesOf($j));

        $invite = $this->submit('/redaction/utilisateurs/invitations', ['email' => 'neuf@exemple.test', 'name' => 'Neuf', 'role' => 'contributeur']);
        self::assertRedirect('/redaction/utilisateurs', $invite);
        self::assertContains('neuf@exemple.test', $this->mailer->recipients());
        self::assertStringContainsString('/redaction/invitation/', $this->mailer->messages[array_key_last($this->mailer->messages)]['body']);
    }
}
