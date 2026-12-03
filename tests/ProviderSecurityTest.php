<?php

namespace MultipleLocalAuth\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guards de segurança aplicados ao Provider.php.
 *
 * O Provider depende do App do Mapas Culturais (banco, sessão, hooks) e não
 * boota em isolation — por isso estes testes travam a nível de fonte as
 * correções de vulnerabilidade, impedindo regressão silenciosa em refactors.
 *
 * A lógica de decisão em si (admin, lockout, CPF, transporte) é testada em
 * AccountLifecycleServiceTest; aqui verificamos que o Provider usa essas
 * regras e que os padrões inseguros não voltam.
 */
class ProviderSecurityTest extends TestCase
{
    private static ?string $source = null;

    public static function setUpBeforeClass(): void
    {
        self::$source = file_get_contents(__DIR__ . '/../Provider.php');
    }

    /**
     * Extrai o corpo de um método ou hook do fonte, do identificador até a
     * próxima declaração de método no mesmo nível de indentação.
     */
    private function methodBody(string $signature): string
    {
        $start = strpos(self::$source, $signature);
        $this->assertIsInt($start, "Assinatura não encontrada no fonte: {$signature}");

        $next = strpos(self::$source, "\n    function ", $start + strlen($signature));

        return substr(self::$source, $start, $next === false ? null : $next - $start);
    }

    /**
     * Código sem comentários (T_COMMENT/T_DOC_COMMENT): guards de padrões
     * perigosos devem avaliar apenas código executável, não texto de comentário.
     */
    private function codeWithoutComments(): string
    {
        $code = '';
        foreach (\token_get_all(self::$source) as $token) {
            if (is_array($token) && in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    // --- Fix: unserialize de input do usuário (object injection / RCE) ---

    public function testNoUnserializeOfUserInput(): void
    {
        $this->assertStringNotContainsString('unserialize', $this->codeWithoutComments());
    }

    public function testOpauthCallbackTransportIsPinnedToSession(): void
    {
        $this->assertStringContainsString("'callback_transport' => 'session'", self::$source);
    }

    // --- Fix: endpoints admin de credencial sem checagem de permissão ---

    public function testAdminPreconditionRequiresAdminAndRespectsHigherRoles(): void
    {
        $body = $this->methodBody('function adminUserModificationPrecondition(');

        $this->assertStringContainsString("is('admin')", $body);
        $this->assertStringContainsString("is('guest')", $body);
        $this->assertStringContainsString('targetOutranksActor(', $body);
        $this->assertStringContainsString('adminUserModificationError(', $body);
    }

    public function testAdminChangeUserPasswordChecksAdminBeforeAnyMutation(): void
    {
        $body = $this->methodBody('function adminchangeuserpassword()');

        $guardPos = strpos($body, 'adminUserModificationPrecondition(');
        $hashPos = strpos($body, 'hashPassword');

        $this->assertIsInt($guardPos, 'adminchangeuserpassword() precisa checar permissão de admin');
        $this->assertIsInt($hashPos, 'adminchangeuserpassword() precisa definir a nova senha');
        $this->assertLessThan($hashPos, $guardPos, 'A checagem de admin deve vir ANTES de qualquer mutação de senha');
    }

    public function testAdminChangeUserEmailHookChecksAdmin(): void
    {
        $body = $this->methodBody("hook('POST(auth.adminchangeuseremail)'");

        $guardPos = strpos($body, 'adminUserModificationPrecondition(');
        $assignEmailPos = strpos($body, '$user->email =');

        $this->assertIsInt($guardPos, 'hook adminchangeuseremail precisa checar permissão de admin');
        $this->assertIsInt($assignEmailPos);
        $this->assertLessThan($assignEmailPos, $guardPos, 'A checagem de admin deve vir ANTES de alterar o e-mail');
        $this->assertStringContainsString('Usuário não encontrado', $body);
        $this->assertStringContainsString('403', $body);
    }

    // --- Fix: SQL injection no validateRegisterFields ---

    public function testNoRawSqlInterpolationInRegisterValidation(): void
    {
        $code = $this->codeWithoutComments();

        $this->assertStringNotContainsString('fetchAll(', $code);
        $this->assertStringNotContainsString(
            'SELECT * FROM agent_meta',
            $code,
            'O lookup de CPF na validação de registro deve usar o repositório (parametrizado)'
        );
        $this->assertDoesNotMatchRegularExpression('/value IN \\(\'\\{/', $code);
    }

    public function testCpfLookupUsesNormalizedValuesViaService(): void
    {
        $body = $this->methodBody('function validateRegisterFields()');

        $this->assertStringContainsString('cpfLookupValues(', $body);
        $this->assertStringContainsString("findBy([", $body);
    }

    // --- Fix: lockout não pode ser contornado por senha correta ---

    public function testLoginBlockedReturnsBeforePasswordVerify(): void
    {
        $body = $this->methodBody('function doLogin()');

        $blockedPos = strpos($body, 'isLoginBlocked(');
        $verifyPos = strpos($body, 'password_verify(');

        $this->assertIsInt($blockedPos, 'doLogin() precisa usar isLoginBlocked()');
        $this->assertIsInt($verifyPos);
        $this->assertLessThan(
            $verifyPos,
            $blockedPos,
            'A checagem de bloqueio deve vir ANTES de password_verify: senha correta não pode cortar o lockout'
        );
    }

    public function testLoginOnlyAuthenticatesWithoutErrors(): void
    {
        $body = $this->methodBody('function doLogin()');

        $this->assertSame(1, substr_count($body, '$this->authenticateUser('), 'doLogin() deve autenticar num único ponto');
        $this->assertMatchesRegularExpression(
            '/if \\(AccountLifecycleService::canAuthenticate\\(\\$hasErrors, \\$userToLogin\\)\\) \\{\\s*\\$this->authenticateUser\\(\\$userToLogin\\);/',
            $body,
            'Senha correta com outro erro (e-mail não confirmado, CPF duplicado) não pode criar sessão'
        );
    }

    public function testLoginBlockedReturnsEarly(): void
    {
        $body = $this->methodBody('function doLogin()');
        $blockedPos = strpos($body, 'isLoginBlocked(');
        $after = substr($body, $blockedPos, 400);

        $this->assertStringContainsString('return [', $after, 'Bloqueio deve encerrar o login na hora');
    }

    public function testCpfLoginAttemptsCountTowardsLockout(): void
    {
        $body = $this->methodBody('function doLogin()');

        $this->assertStringContainsString('middlewareLoginAttempts(false, $user)', $body);
        $this->assertStringContainsString('middlewareLoginAttempts(true, $user)', $body);
        $this->assertStringContainsString('function middlewareLoginAttempts($deleteBlockedTime = false, $user = null)', self::$source);
    }

    // --- Fix: session fixation ---

    public function testAuthenticateUserRegeneratesSessionId(): void
    {
        $body = $this->methodBody('function authenticateUser(');

        $regenPos = strpos($body, 'session_regenerate_id(true)');
        $sessionPos = strpos($body, 'multipleLocalUserId');

        $this->assertIsInt($regenPos, 'authenticateUser() precisa regenerar o ID da sessão');
        $this->assertIsInt($sessionPos);
        // A regeneração precisa ocorrer antes de gravar o usuário na sessão.
        $this->assertLessThan($sessionPos, $regenPos);
    }

    // --- Fix: changepassword exige autenticação explícita ---

    public function testChangePasswordHookRequiresAuthentication(): void
    {
        $body = $this->methodBody("hook('POST(auth.changepassword)'");

        $this->assertStringContainsString('requireAuthentication()', $body);
    }

    // --- Chave mestra (email_admin[[conta_alvo]]) removida: admin não entra como outra conta ---

    public function testSkeletonKeyLoginWasRemoved(): void
    {
        $body = $this->methodBody('function doLogin()');

        $this->assertDoesNotMatchRegularExpression('/skeleton/i', $body);
        $this->assertStringNotContainsString('[[', $body, 'O formato email[[alvo]] não pode voltar a ser interpretado');
        $this->assertStringNotContainsString('\\[\\[', $body);
        $this->assertStringNotContainsString('emailToLogin', $body);
    }

    public function testLoginAlwaysAuthenticatesTheAccountWhosePasswordWasChecked(): void
    {
        $body = $this->methodBody('function doLogin()');

        // A conta que entra é a mesma cuja senha foi verificada: nada de trocar de usuário no meio.
        $this->assertSame(1, substr_count($body, '$userToLogin = $user;'));
        $this->assertSame(0, preg_match('/\$userToLogin\s*=\s*+(?!\$user;)/', $body), '$userToLogin só pode receber $user');
        $this->assertStringNotContainsString("is('admin')", $body);
    }
}
