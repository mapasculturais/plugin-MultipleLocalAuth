<?php

namespace MultipleLocalAuth\Tests;

use MultipleLocalAuth\AccountLifecycleService;
use PHPUnit\Framework\TestCase;

/**
 * Testes unitários das regras de troca de senha forçada e recuperação de conta na lixeira.
 * Rodar a partir deste plugin:
 *   composer install
 *   vendor/bin/phpunit
 */
class AccountLifecycleServiceTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    // --- Force password change ---

    public function testMustChangePasswordOnlyWhenFlagIsOne(): void
    {
        $this->assertTrue(AccountLifecycleService::mustChangePassword('1'));
        $this->assertFalse(AccountLifecycleService::mustChangePassword('0'));
        $this->assertFalse(AccountLifecycleService::mustChangePassword(null));
        $this->assertFalse(AccountLifecycleService::mustChangePassword(''));
        $this->assertFalse(AccountLifecycleService::mustChangePassword('true'));
    }

    public function testForcePasswordChangeRequiresAdmin(): void
    {
        $this->assertSame('permission', AccountLifecycleService::forcePasswordChangeError(false, true));
        $this->assertSame('permission', AccountLifecycleService::forcePasswordChangeError(false, false));
    }

    public function testForcePasswordChangeRequiresExistingUser(): void
    {
        $this->assertSame('not_found', AccountLifecycleService::forcePasswordChangeError(true, false));
    }

    public function testForcePasswordChangeOkForAdminWithUser(): void
    {
        $this->assertNull(AccountLifecycleService::forcePasswordChangeError(true, true));
    }

    public function testCanDoForcedPasswordChangeRequiresPendingFlag(): void
    {
        $this->assertTrue(AccountLifecycleService::canDoForcedPasswordChange(true));
        $this->assertFalse(AccountLifecycleService::canDoForcedPasswordChange(false));
    }

    public function testMetadataConstantsMatchRegisteredKeys(): void
    {
        $this->assertSame('forcePasswordChange', AccountLifecycleService::FORCE_PASSWORD_CHANGE_METADATA);
        $this->assertSame('pendingTrashRestoreConfirm', AccountLifecycleService::PENDING_TRASH_RESTORE_CONFIRM_METADATA);
        $this->assertSame('pendingTrashRestoreUserId', AccountLifecycleService::PENDING_TRASH_RESTORE_SESSION_KEY);
    }

    // --- Trash restore on login ---

    public function testShouldOfferTrashRestoreWhenPasswordOkAndStatusTrash(): void
    {
        $this->assertTrue(AccountLifecycleService::shouldOfferTrashRestore(
            false,
            AccountLifecycleService::STATUS_TRASH
        ));
    }

    public function testShouldNotOfferTrashRestoreWhenOtherErrorsExist(): void
    {
        $this->assertFalse(AccountLifecycleService::shouldOfferTrashRestore(
            true,
            AccountLifecycleService::STATUS_TRASH
        ));
    }

    public function testShouldNotOfferTrashRestoreWhenAccountIsActive(): void
    {
        $this->assertFalse(AccountLifecycleService::shouldOfferTrashRestore(false, 1));
        $this->assertFalse(AccountLifecycleService::shouldOfferTrashRestore(false, 0));
    }

    public function testBuildAccountInTrashLoginResultShape(): void
    {
        $errors = ['login' => []];
        $result = AccountLifecycleService::buildAccountInTrashLoginResult('Maria Silva', $errors);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['accountInTrash']);
        $this->assertSame('Maria Silva', $result['profileName']);
        $this->assertSame($errors, $result['errors']);
    }

    public function testBuildAccountInTrashLoginResultWithEmptyProfileName(): void
    {
        $result = AccountLifecycleService::buildAccountInTrashLoginResult('');
        $this->assertSame('', $result['profileName']);
        $this->assertSame([], $result['errors']);
    }

    // --- confirmRestoreAccount preconditions ---

    public function testConfirmRestoreExpiredWithoutSession(): void
    {
        $user = (object) ['status' => AccountLifecycleService::STATUS_TRASH];
        $this->assertSame('expired', AccountLifecycleService::confirmRestoreError(null, $user));
        $this->assertSame('expired', AccountLifecycleService::confirmRestoreError(0, $user));
    }

    public function testConfirmRestoreNotTrashWhenUserMissingOrActive(): void
    {
        $this->assertSame(
            'not_trash',
            AccountLifecycleService::confirmRestoreError(42, null)
        );

        $active = (object) ['status' => 1];
        $this->assertSame(
            'not_trash',
            AccountLifecycleService::confirmRestoreError(42, $active)
        );
    }

    public function testConfirmRestoreOkWhenUserInTrash(): void
    {
        $trashed = (object) ['status' => AccountLifecycleService::STATUS_TRASH];
        $this->assertNull(AccountLifecycleService::confirmRestoreError(42, $trashed));
    }

    // --- Email confirm restores trash ---

    public function testShouldRestoreOnEmailConfirmOnlyWhenPendingFlagIsOne(): void
    {
        $this->assertTrue(AccountLifecycleService::shouldRestoreOnEmailConfirm('1'));
        $this->assertFalse(AccountLifecycleService::shouldRestoreOnEmailConfirm('0'));
        $this->assertFalse(AccountLifecycleService::shouldRestoreOnEmailConfirm(null));
        $this->assertFalse(AccountLifecycleService::shouldRestoreOnEmailConfirm(''));
    }

    // --- restoreUserFromTrash helpers ---

    public function testRelatedEntityTypesToRestore(): void
    {
        $types = AccountLifecycleService::relatedEntityTypesToRestore();
        $this->assertSame(
            ['agents', 'spaces', 'projects', 'opportunities', 'events'],
            $types
        );
    }

    public function testEntityShouldBeUndeletedOnlyWhenInTrash(): void
    {
        $this->assertTrue(AccountLifecycleService::entityShouldBeUndeleted(AccountLifecycleService::STATUS_TRASH));
        $this->assertFalse(AccountLifecycleService::entityShouldBeUndeleted(1));
        $this->assertFalse(AccountLifecycleService::entityShouldBeUndeleted(0));
    }

    // --- Session pending restore ---

    public function testPendingTrashRestoreSessionRoundtrip(): void
    {
        $this->assertNull(AccountLifecycleService::getPendingTrashRestoreUserId());

        AccountLifecycleService::storePendingTrashRestore(99);
        $this->assertSame(99, AccountLifecycleService::getPendingTrashRestoreUserId());
        $this->assertSame(
            99,
            $_SESSION[AccountLifecycleService::PENDING_TRASH_RESTORE_SESSION_KEY]
        );

        AccountLifecycleService::clearPendingTrashRestore();
        $this->assertNull(AccountLifecycleService::getPendingTrashRestoreUserId());
        $this->assertArrayNotHasKey(
            AccountLifecycleService::PENDING_TRASH_RESTORE_SESSION_KEY,
            $_SESSION
        );
    }

    // --- Ações admin sobre credenciais de outro usuário ---

    public function testAdminModificationDeniedForNonAdmin(): void
    {
        $this->assertSame('permission', AccountLifecycleService::adminUserModificationError(false, true));
        $this->assertSame('permission', AccountLifecycleService::adminUserModificationError(false, false));
        $this->assertSame('permission', AccountLifecycleService::adminUserModificationError(false, true, true));
    }

    public function testAdminModificationRequiresExistingUser(): void
    {
        $this->assertSame('not_found', AccountLifecycleService::adminUserModificationError(true, false));
    }

    public function testAdminCannotModifyUserWithHigherRole(): void
    {
        $this->assertSame('permission', AccountLifecycleService::adminUserModificationError(true, true, true));
    }

    public function testAdminModificationOk(): void
    {
        $this->assertNull(AccountLifecycleService::adminUserModificationError(true, true, false));
    }

    public function testTargetOutranksActor(): void
    {
        $has = fn (array $roles) => fn (string $role) => in_array($role, $roles, true);

        // admin comum mexendo em superAdmin: barrado
        $this->assertTrue(AccountLifecycleService::targetOutranksActor($has(['superAdmin']), $has([])));
        // superAdmin mexendo em superAdmin: ok
        $this->assertFalse(AccountLifecycleService::targetOutranksActor($has(['superAdmin']), $has(['superAdmin'])));
        // superAdmin mexendo em saasAdmin: barrado
        $this->assertTrue(AccountLifecycleService::targetOutranksActor($has(['saasAdmin']), $has(['superAdmin'])));
        // alvo sem papel elevado: ok
        $this->assertFalse(AccountLifecycleService::targetOutranksActor($has([]), $has([])));
        $this->assertTrue(AccountLifecycleService::targetOutranksActor($has(['saasSuperAdmin']), $has(['superAdmin', 'saasAdmin'])));
    }

    // --- Bloqueio de login ---

    public function testLoginBlockedWhileTimestampNotReached(): void
    {
        $now = 1_000_000;
        $this->assertTrue(AccountLifecycleService::isLoginBlocked($now + 60, $now));
        $this->assertTrue(AccountLifecycleService::isLoginBlocked((string) ($now + 60), $now));
        $this->assertTrue(AccountLifecycleService::isLoginBlocked($now, $now));
    }

    public function testLoginNotBlockedWhenExpiredOrUnset(): void
    {
        $now = 1_000_000;
        $this->assertFalse(AccountLifecycleService::isLoginBlocked($now - 1, $now));
        $this->assertFalse(AccountLifecycleService::isLoginBlocked(0, $now));
        $this->assertFalse(AccountLifecycleService::isLoginBlocked(null, $now));
        $this->assertFalse(AccountLifecycleService::isLoginBlocked('', $now));
    }

    // --- Autenticação só sem erros ---

    public function testCanAuthenticateOnlyWithoutErrorsAndWithUser(): void
    {
        $user = new \stdClass();
        $this->assertTrue(AccountLifecycleService::canAuthenticate(false, $user));
        $this->assertFalse(AccountLifecycleService::canAuthenticate(true, $user));
        $this->assertFalse(AccountLifecycleService::canAuthenticate(false, null));
        $this->assertFalse(AccountLifecycleService::canAuthenticate(true, null));
    }

    // --- CPF para busca ---

    public function testCpfLookupValuesNormalizes(): void
    {
        $expected = ['529.982.247-25', '52998224725'];
        $this->assertSame($expected, AccountLifecycleService::cpfLookupValues('529.982.247-25'));
        $this->assertSame($expected, AccountLifecycleService::cpfLookupValues('52998224725'));
        $this->assertSame($expected, AccountLifecycleService::cpfLookupValues(' 529 982 247 25 '));
    }

    public function testCpfLookupValuesDropsInjectedText(): void
    {
        $values = AccountLifecycleService::cpfLookupValues("52998224725') OR ''=('");
        $this->assertSame(['529.982.247-25', '52998224725'], $values);
        foreach ($values as $value) {
            $this->assertMatchesRegularExpression('/^[\d.\-]+$/', $value);
        }
    }

    public function testCpfLookupValuesEmptyForInvalidLength(): void
    {
        $this->assertSame([], AccountLifecycleService::cpfLookupValues(''));
        $this->assertSame([], AccountLifecycleService::cpfLookupValues(null));
        $this->assertSame([], AccountLifecycleService::cpfLookupValues('123'));
        $this->assertSame([], AccountLifecycleService::cpfLookupValues('123456789012'));
    }
}
