<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Rbac\RequirePermission;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppTestCase;

/** US6 : comptes, rôles et sécurité du back-office (T014). */
final class AuthTest extends AppTestCase
{
    /** @return iterable<string, array{string}> */
    public static function smsRoles(): iterable
    {
        foreach (['administrateur', 'directeur_publication', 'redacteur_en_chef', 'secretaire_redaction', 'commercial'] as $role) {
            yield $role => [$role];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function passwordOnlyRoles(): iterable
    {
        foreach (['journaliste', 'contributeur', 'moderateur'] as $role) {
            yield $role => [$role];
        }
    }

    // Scénario 1 : code SMS exigé à chaque connexion pour les rôles sensibles

    #[DataProvider('smsRoles')]
    public function testSensitiveRolesNeedTheSmsCode(string $role): void
    {
        $this->makeUser([$role], 'sensible@exemple.test', '+237690112233');

        $step1 = $this->submit('/redaction/connexion', ['email' => 'sensible@exemple.test', 'password' => self::PASSWORD]);
        self::assertRedirect('/redaction/connexion/code', $step1);
        self::assertSame('+237690112233', $this->otp->sent[0]['phone']);
        self::assertRedirect('/redaction/connexion', $this->get('/redaction'), 'pas encore connecté');

        $wrong = $this->submit('/redaction/connexion/code', ['code' => '000000']);
        self::assertSame(200, $wrong->getStatusCode());
        self::assertStringContainsString('Code incorrect', $this->body($wrong));

        $ok = $this->submit('/redaction/connexion/code', ['code' => $this->otp->lastCode()]);
        self::assertRedirect('/redaction', $ok);
        self::assertNotSame('/redaction/connexion', $this->get('/redaction')->getHeaderLine('Location'));
        self::assertCount(1, $this->audit('connexion.reussie'));
    }

    /** Décision du porteur (2026-12-26) : connexion par e-mail et mot de passe seulement, sauf si LOGIN_SMS_CODE=1. */
    #[DataProvider('smsRoles')]
    public function testWithoutSmsSettingEveryRoleUsesEmailAndPasswordOnly(string $role): void
    {
        $this->configure(['LOGIN_SMS_CODE' => '0']);
        $this->makeUser([$role], 'sensible@exemple.test', '+237690112233');

        self::assertRedirect('/redaction', $this->submit('/redaction/connexion', ['email' => 'sensible@exemple.test', 'password' => self::PASSWORD]));
        self::assertSame([], $this->otp->sent, 'aucun SMS envoyé');
        self::assertNotSame('/redaction/connexion', $this->get('/redaction')->getHeaderLine('Location'));
    }

    public function testWithoutSmsSettingInvitationAsksNoPhoneAndShowsNoBackupCodes(): void
    {
        $this->configure(['LOGIN_SMS_CODE' => '0']);
        $rc = $this->makeUser(['redacteur_en_chef'], 'rc@exemple.test');
        $token = $this->service(\App\Common\Rbac\RoleAssignment::class)->invite($rc, 'sec@exemple.test', 'Secrétaire', null, 'secretaire_redaction', []);

        self::assertStringNotContainsString('name="phone"', $this->body($this->get("/redaction/invitation/$token")));
        $ok = $this->submit("/redaction/invitation/$token", ['password' => self::PASSWORD, 'password_confirm' => self::PASSWORD]);
        self::assertContains($ok->getStatusCode(), [200, 302, 303]);
        self::assertSame(0, preg_match_all('/\b[a-z2-9]{4}-[a-z2-9]{4}\b/', $this->body($ok)), 'pas de codes de secours sans code SMS');
        self::assertNotFalse($this->pdo->query("SELECT id FROM users WHERE email = 'sec@exemple.test' AND status = 'active'")->fetchColumn());
    }

    #[DataProvider('passwordOnlyRoles')]
    public function testOtherNewsroomRolesUseThePasswordOnly(string $role): void
    {
        $this->makeUser([$role], 'plume@exemple.test');

        self::assertRedirect('/redaction', $this->submit('/redaction/connexion', ['email' => 'plume@exemple.test', 'password' => self::PASSWORD]));
        self::assertSame([], $this->otp->sent);
    }

    public function testSmsCodeLastsFiveMinutesAndAllowsThreeTries(): void
    {
        $this->makeUser(['redacteur_en_chef'], 'rc@exemple.test');
        $this->submit('/redaction/connexion', ['email' => 'rc@exemple.test', 'password' => self::PASSWORD]);
        $this->clock->advance('+6 minutes');
        self::assertStringContainsString('Code expiré', $this->body($this->submit('/redaction/connexion/code', ['code' => $this->otp->lastCode()])));

        $this->submit('/redaction/connexion', ['email' => 'rc@exemple.test', 'password' => self::PASSWORD]);
        $good = $this->otp->lastCode();
        foreach ([1, 2, 3] as $_) {
            $this->submit('/redaction/connexion/code', ['code' => '999999']);
        }
        $fourth = $this->submit('/redaction/connexion/code', ['code' => $good]);
        self::assertStringContainsString('Trop d’essais', $this->body($fourth));
    }

    // Scénario 2 : codes de secours

    public function testBackupCodeWorksOnceWhenSmsIsUnavailable(): void
    {
        $id = $this->makeUser(['secretaire_redaction'], 'sr@exemple.test');
        $codes = $this->service(\App\Common\Auth\BackupCodes::class)->generate($id);
        self::assertCount(10, $codes);
        $this->otp->down = true;

        $step1 = $this->submit('/redaction/connexion', ['email' => 'sr@exemple.test', 'password' => self::PASSWORD]);
        self::assertRedirect('/redaction/connexion/code', $step1);
        self::assertStringContainsString('code de secours', $this->body($this->get('/redaction/connexion/code')));

        self::assertRedirect('/redaction', $this->submit('/redaction/connexion/code', ['code' => $codes[0]]));
        self::assertCount(1, $this->audit('connexion.code_secours'));

        $this->submit('/redaction/deconnexion');
        $this->submit('/redaction/connexion', ['email' => 'sr@exemple.test', 'password' => self::PASSWORD]);
        self::assertStringContainsString('Code incorrect', $this->body($this->submit('/redaction/connexion/code', ['code' => $codes[0]])));
        self::assertRedirect('/redaction', $this->submit('/redaction/connexion/code', ['code' => strtoupper($codes[1])]));
    }

    // Scénario 3 : pas de lien de connexion sans mot de passe

    public function testNoPasswordlessLink(): void
    {
        $page = $this->body($this->get('/redaction/connexion'));
        self::assertStringContainsString('type="password"', $page);
        self::assertStringNotContainsString('lien de connexion', strtolower($page));
        self::assertSame(404, $this->get('/redaction/connexion/lien')->getStatusCode());
    }

    // Scénario 4 : verrouillage 15 minutes après 5 échecs

    public function testAccountLocksForFifteenMinutesAfterFiveFailures(): void
    {
        $this->makeUser(['journaliste'], 'j@exemple.test');
        for ($i = 0; $i < 5; $i++) {
            self::assertStringContainsString('E-mail ou mot de passe incorrect', $this->body(
                $this->submit('/redaction/connexion', ['email' => 'j@exemple.test', 'password' => 'faux'])
            ));
        }
        $sixth = $this->submit('/redaction/connexion', ['email' => 'j@exemple.test', 'password' => self::PASSWORD]);
        self::assertStringContainsString('verrouillé', $this->body($sixth));
        self::assertCount(1, $this->audit('connexion.verrouillage'));

        $this->clock->advance('+16 minutes');
        self::assertRedirect('/redaction', $this->submit('/redaction/connexion', ['email' => 'j@exemple.test', 'password' => self::PASSWORD]));
    }

    public function testUnknownEmailAndSuspendedAccountGetTheGenericMessage(): void
    {
        $this->makeUser(['journaliste'], 'parti@exemple.test', status: 'suspended');

        foreach (['inconnu@exemple.test', 'parti@exemple.test'] as $email) {
            $page = $this->body($this->submit('/redaction/connexion', ['email' => $email, 'password' => self::PASSWORD]));
            self::assertStringContainsString('E-mail ou mot de passe incorrect', $page);
        }
    }

    public function testLoginFormRequiresTheCsrfToken(): void
    {
        $this->makeUser(['journaliste'], 'j@exemple.test');

        self::assertSame(403, $this->request('POST', '/redaction/connexion', ['email' => 'j@exemple.test', 'password' => self::PASSWORD])->getStatusCode());
    }

    public function testSessionEndsAfterFourHoursIdle(): void
    {
        $this->loginAs($this->makeUser(['journaliste']));
        self::assertSame(200, $this->get('/redaction/tableau-de-bord')->getStatusCode());

        $this->clock->advance('+4 hours 1 minute');
        self::assertRedirect('/redaction/connexion', $this->get('/redaction/tableau-de-bord'));
    }

    // Scénario 5 : administrateur et commercial sans accès éditorial

    public function testAdminAndCommercialCannotReachEditorialPages(): void
    {
        $this->app()->get('/redaction/_sonde', fn ($rq, $rs) => $rs)
            ->add(new RequirePermission('editorial.write'))
            ->add($this->service(\App\Common\Auth\RequireLogin::class));

        foreach (['administrateur', 'commercial'] as $role) {
            $this->loginAs($this->makeUser([$role]));
            self::assertSame(403, $this->get('/redaction/_sonde')->getStatusCode(), $role);
            self::assertSame(403, $this->get('/redaction/tableau-de-bord')->getStatusCode(), $role);
        }
        $this->loginAs($this->makeUser(['journaliste']));
        self::assertSame(200, $this->get('/redaction/_sonde')->getStatusCode());
    }

    public function testDirectorReadsEverythingButCannotWriteOrPublish(): void
    {
        $permissions = \App\Common\Rbac\Roles::permissionsOf(['directeur_publication']);

        foreach (['editorial.read', 'editorial.unpublish', 'prices.validate', 'reprise.follow', 'users.manage', 'audit.read', 'monetisation.read'] as $p) {
            self::assertContains($p, $permissions);
        }
        self::assertNotContains('editorial.write', $permissions);
        self::assertNotContains('editorial.publish', $permissions);
        self::assertNotContains('monetisation.manage', $permissions);
    }

    // Scénario 6 : rubriques autorisées

    public function testJournalistIsLimitedToAuthorisedSections(): void
    {
        $politique = $this->makeSection('Politique', 'Politics');
        $sport = $this->makeSection('Sport', 'Sport');
        $access = $this->service(\App\Common\Rbac\SectionAccess::class);
        $users = $this->service(\App\Common\Auth\Users::class);

        $journaliste = $users->current($this->makeUser(['journaliste'], sections: [$politique]));
        self::assertTrue($access->allows($journaliste, $politique));
        self::assertFalse($access->allows($journaliste, $sport));

        $contributeur = $users->current($this->makeUser(['contributeur']));
        self::assertFalse($access->allows($contributeur, $sport), 'sans rubrique attribuée, aucune');

        $sr = $users->current($this->makeUser(['secretaire_redaction']));
        self::assertTrue($access->allows($sr, $sport), 'le secrétariat voit toutes les rubriques');

        $admin = $users->current($this->makeUser(['administrateur']));
        self::assertFalse($access->allows($admin, $sport));
    }

    // Scénario 7 : invitation valable 72 h

    public function testInvitationExpiresAfter72Hours(): void
    {
        $rc = $this->makeUser(['redacteur_en_chef']);
        $assign = $this->service(\App\Common\Rbac\RoleAssignment::class);
        $fresh = $assign->invite($rc, 'nouvelle@exemple.test', 'Awa Nouvelle', null, 'journaliste', []);
        $old = $assign->invite($rc, 'tardif@exemple.test', 'Paul Tardif', null, 'journaliste', []);

        $this->clock->advance('+71 hours');
        self::assertSame(200, $this->get("/redaction/invitation/$fresh")->getStatusCode());
        $accepted = $this->submit("/redaction/invitation/$fresh", ['password' => self::PASSWORD, 'password_confirm' => self::PASSWORD]);
        self::assertRedirect('/redaction/connexion', $accepted);
        $new = (int) $this->pdo->query("SELECT id FROM users WHERE email = 'nouvelle@exemple.test'")->fetchColumn();
        self::assertSame(['journaliste'], $this->rolesOf($new));

        $this->clock->advance('+2 hours');
        $expired = $this->get("/redaction/invitation/$old");
        self::assertSame(410, $expired->getStatusCode());
        self::assertStringContainsString('expirée', $this->body($expired));
        self::assertSame(404, $this->get('/redaction/invitation/inexistante')->getStatusCode());
    }

    public function testInvitationOfSensitiveRoleNeedsPhoneAndShowsBackupCodes(): void
    {
        $dp = $this->makeUser(['directeur_publication']);
        $token = $this->service(\App\Common\Rbac\RoleAssignment::class)
            ->invite($dp, 'sec@exemple.test', 'Ngo Secrétaire', null, 'secretaire_redaction', []);

        $noPhone = $this->submit("/redaction/invitation/$token", ['password' => self::PASSWORD, 'password_confirm' => self::PASSWORD]);
        self::assertStringContainsString('numéro de téléphone', $this->body($noPhone));

        $ok = $this->submit("/redaction/invitation/$token", ['password' => self::PASSWORD, 'password_confirm' => self::PASSWORD, 'phone' => '690 11 22 33']);
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame(10, preg_match_all('/\b[a-z2-9]{4}-[a-z2-9]{4}\b/', $this->body($ok)));
        self::assertSame('+237690112233', $this->pdo->query("SELECT phone FROM users WHERE email = 'sec@exemple.test'")->fetchColumn());
    }

    public function testWeakPasswordIsRefused(): void
    {
        $rc = $this->makeUser(['redacteur_en_chef']);
        $token = $this->service(\App\Common\Rbac\RoleAssignment::class)->invite($rc, 'n@exemple.test', 'N', null, 'journaliste', []);

        $page = $this->submit("/redaction/invitation/$token", ['password' => 'court', 'password_confirm' => 'court']);
        self::assertStringContainsString('12 caractères', $this->body($page));
    }

    // Scénario 14 : page d'arrivée par rôle, rien de non publié pour l'administrateur et le commercial

    public function testLandingPageDependsOnTheRole(): void
    {
        $cases = [
            'directeur_publication' => '/redaction/tableau-de-bord',
            'redacteur_en_chef' => '/redaction/tableau-de-bord',
            'journaliste' => '/redaction/tableau-de-bord',
            'commercial' => '/redaction/monetisation',
            'administrateur' => '/redaction/utilisateurs',
        ];
        foreach ($cases as $role => $landing) {
            $this->loginAs($this->makeUser([$role]));
            self::assertRedirect($landing, $this->get('/redaction'));
            self::assertSame(200, $this->get($landing)->getStatusCode(), $role);
        }
    }

    public function testDirectorDashboardShowsPricesAndReprise(): void
    {
        $this->loginAs($this->makeUser(['directeur_publication']));
        $page = $this->body($this->get('/redaction/tableau-de-bord'));
        self::assertStringContainsString('Prix à valider', $page);
        self::assertStringContainsString('Reprise', $page);

        $this->loginAs($this->makeUser(['journaliste']));
        self::assertStringNotContainsString('Prix à valider', $this->body($this->get('/redaction/tableau-de-bord')));
    }

    public function testAdminAndCommercialMenusHaveNoEditorialEntry(): void
    {
        foreach (['administrateur' => '/redaction/utilisateurs', 'commercial' => '/redaction/monetisation'] as $role => $landing) {
            $this->loginAs($this->makeUser([$role]));
            $page = $this->body($this->get($landing));
            self::assertStringNotContainsString('/redaction/tableau-de-bord', $page, $role);
            self::assertStringNotContainsString('/redaction/articles', $page, $role);
        }
    }

    public function testLogout(): void
    {
        $this->loginAs($this->makeUser(['journaliste']));
        self::assertRedirect('/redaction/connexion', $this->submit('/redaction/deconnexion'));
        self::assertRedirect('/redaction/connexion', $this->get('/redaction'));
    }

    // Installation des premiers comptes

    public function testInstallationCreatesTheDirectorAndInvitesTheFirstChiefEditor(): void
    {
        $this->configure(['INSTALL_TOKEN' => 'jeton-remis-par-tru-group']);
        self::assertSame(404, $this->get('/installation/mauvais-jeton')->getStatusCode());
        self::assertSame(200, $this->get('/installation/jeton-remis-par-tru-group')->getStatusCode());

        $done = $this->submit('/installation/jeton-remis-par-tru-group', [
            'dp_name' => 'Directrice Publication', 'dp_email' => 'dp@exemple.test', 'dp_phone' => '+237699000000',
            'dp_password' => self::PASSWORD, 'dp_password_confirm' => self::PASSWORD,
            'rc_name' => 'Rédacteur Chef', 'rc_email' => 'rc@exemple.test', 'rc_phone' => '+237699000001',
        ]);
        self::assertSame(200, $done->getStatusCode());
        $dp = (int) $this->pdo->query("SELECT id FROM users WHERE email = 'dp@exemple.test'")->fetchColumn();
        self::assertSame(['directeur_publication'], $this->rolesOf($dp));
        self::assertSame(10, preg_match_all('/\b[a-z2-9]{4}-[a-z2-9]{4}\b/', $this->body($done)), 'codes de secours affichés une fois');
        self::assertSame(['rc@exemple.test'], $this->mailer->recipients(), 'invitation envoyée au rédacteur en chef');
        self::assertSame('redacteur_en_chef', $this->pdo->query('SELECT role_code FROM invitations')->fetchColumn());
        self::assertSame(15, (int) $this->pdo->query('SELECT COUNT(*) FROM sections')->fetchColumn(), 'les 9 rubriques et 6 sous-rubriques du lancement');

        self::assertSame(404, $this->get('/installation/jeton-remis-par-tru-group')->getStatusCode(), 'jeton à usage unique');
    }

    public function testInstallationCanInviteTheFirstAdministrator(): void
    {
        $this->configure(['INSTALL_TOKEN' => 'jeton-remis-par-tru-group']);
        self::assertStringContainsString('admin_email', $this->body($this->get('/installation/jeton-remis-par-tru-group')));

        $refused = $this->submit('/installation/jeton-remis-par-tru-group', [
            'dp_name' => 'Directrice Publication', 'dp_email' => 'dp@exemple.test', 'dp_phone' => '+237699000000',
            'dp_password' => self::PASSWORD, 'dp_password_confirm' => self::PASSWORD,
            'rc_name' => 'Rédacteur Chef', 'rc_email' => 'rc@exemple.test',
            'admin_name' => 'Admin', 'admin_email' => 'rc@exemple.test',
        ]);
        self::assertStringContainsString('comptes distincts', $this->body($refused), 'un compte de la rédaction ne peut pas être administrateur');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());

        $done = $this->submit('/installation/jeton-remis-par-tru-group', [
            'dp_name' => 'Directrice Publication', 'dp_email' => 'dp@exemple.test', 'dp_phone' => '+237699000000',
            'dp_password' => self::PASSWORD, 'dp_password_confirm' => self::PASSWORD,
            'rc_name' => 'Rédacteur Chef', 'rc_email' => 'rc@exemple.test',
            'admin_name' => 'Admin Technique', 'admin_email' => 'admin@exemple.test', 'admin_phone' => '+237699000003',
        ]);
        self::assertSame(200, $done->getStatusCode());
        self::assertStringContainsString('admin@exemple.test', $this->body($done));
        $sent = $this->mailer->recipients();
        sort($sent);
        self::assertSame(['admin@exemple.test', 'rc@exemple.test'], $sent);
        self::assertSame(['redacteur_en_chef', 'administrateur'], $this->pdo->query('SELECT role_code FROM invitations ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));

        // L'administrateur accepte son invitation (le DP ne pourrait pas l'inviter lui-même, mais l'installation, si)
        $mail = array_values(array_filter($this->mailer->messages, fn ($m) => $m['to'] === 'admin@exemple.test'))[0];
        self::assertSame(1, preg_match('#/redaction/invitation/([a-f0-9]+)#', $mail['body'], $m));
        $accepted = $this->submit('/redaction/invitation/' . $m[1], ['password' => self::PASSWORD, 'password_confirm' => self::PASSWORD]);
        self::assertSame(200, $accepted->getStatusCode());
        self::assertStringNotContainsString('ne peut plus attribuer', $this->body($accepted));
        $admin = (int) $this->pdo->query("SELECT id FROM users WHERE email = 'admin@exemple.test'")->fetchColumn();
        self::assertSame(['administrateur'], $this->rolesOf($admin));
    }

    public function testASecondAdministratorInvitationFromTheDirectorIsRefusedOnceAnAdminExists(): void
    {
        $dp = $this->makeUser(['directeur_publication'], 'dp@exemple.test');
        $token = $this->service(\App\Common\Rbac\RoleAssignment::class)->invite($dp, 'admin1@exemple.test', 'Admin 1', '+237699000004', 'administrateur', [], null, installation: true);
        $this->makeUser(['administrateur'], 'autre-admin@exemple.test', '+237699000005');

        $refused = $this->submit("/redaction/invitation/$token", ['password' => self::PASSWORD, 'password_confirm' => self::PASSWORD]);
        self::assertStringContainsString('ne peut plus attribuer', $this->body($refused), 'seul le premier administrateur passe par l’installation');
    }

    public function testDirectorStillCannotInviteAnAdministratorOutsideInstallation(): void
    {
        $dp = $this->makeUser(['directeur_publication'], 'dp@exemple.test');
        $this->expectException(\App\Common\Rbac\RoleChangeRefused::class);
        $this->service(\App\Common\Rbac\RoleAssignment::class)->invite($dp, 'admin@exemple.test', 'Admin', null, 'administrateur', []);
    }

    public function testInstallationIsAbsentWithoutToken(): void
    {
        self::assertSame(404, $this->get('/installation/')->getStatusCode());
        self::assertSame(404, $this->get('/installation/quelque-chose')->getStatusCode());
    }

    public function testNewInstallTokenReplacesTheDirector(): void
    {
        $old = $this->makeUser(['directeur_publication'], 'ancien-dp@exemple.test');
        $this->makeUser(['redacteur_en_chef'], 'rc@exemple.test');
        $this->configure(['INSTALL_TOKEN' => 'nouveau-jeton']);

        $page = $this->body($this->get('/installation/nouveau-jeton'));
        self::assertStringNotContainsString('rc_email', $page, 'un rédacteur en chef existe déjà');

        $this->submit('/installation/nouveau-jeton', [
            'dp_name' => 'Nouveau DP', 'dp_email' => 'dp@exemple.test', 'dp_phone' => '+237699000002',
            'dp_password' => self::PASSWORD, 'dp_password_confirm' => self::PASSWORD,
        ]);
        self::assertSame([], $this->rolesOf($old));
        self::assertSame('suspended', $this->pdo->query("SELECT status FROM users WHERE id = $old")->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id JOIN users u ON u.id = ur.user_id
             WHERE r.code = 'directeur_publication' AND u.status = 'active'"
        )->fetchColumn(), 'un seul directeur de la publication actif');
        self::assertContains('rc@exemple.test', $this->mailer->recipients(), 'le rédacteur en chef est prévenu');
    }
}
