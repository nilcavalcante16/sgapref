<?php

declare(strict_types=1);

namespace App\Security\ActiveDirectory;

use LDAP\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Autenticação no Active Directory por LDAPS.
 *
 * Faz o bind com as credenciais do próprio usuário (UPN login@dominio) e,
 * com essa mesma conexão, lê os dados da conta e confere se ela é membro
 * (direto ou aninhado) do grupo de acesso. Não usa conta de serviço.
 */
class AdClient
{
    /** Regra LDAP_MATCHING_RULE_IN_CHAIN: inclui grupos aninhados. */
    private const IN_CHAIN = '1.2.840.113556.1.4.1941';

    public function __construct(
        #[Autowire(env: 'bool:AD_ENABLED')]
        private readonly bool $enabled,
        #[Autowire(env: 'AD_HOSTS')]
        private readonly string $hosts,
        #[Autowire(env: 'AD_DOMAIN')]
        private readonly string $domain,
        #[Autowire(env: 'AD_BASE_DN')]
        private readonly string $baseDn,
        #[Autowire(env: 'AD_GROUP')]
        private readonly string $group,
        #[Autowire(env: 'AD_CA_FILE')]
        private readonly string $caFile,
        #[Autowire(env: 'int:AD_TIMEOUT')]
        private readonly int $timeout,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled && function_exists('ldap_connect');
    }

    public function getGroup(): string
    {
        return $this->group;
    }

    /**
     * Normaliza o login digitado: aceita "fulano", "DOMINIO\fulano" e
     * "fulano@dominio". Devolve null se não for um sAMAccountName válido.
     */
    public static function normalizeLogin(string $input): ?string
    {
        $login = trim($input);
        if (str_contains($login, '\\')) {
            $login = substr($login, strrpos($login, '\\') + 1);
        }
        if (str_contains($login, '@')) {
            $login = substr($login, 0, strpos($login, '@'));
        }
        $login = mb_strtolower($login);

        if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,19}$/', $login)) {
            return null;
        }

        return $login;
    }

    /**
     * @throws AdAuthenticationException
     */
    public function authenticate(string $login, #[\SensitiveParameter] string $password): AdUserData
    {
        // Bind com senha vazia é "unauthenticated bind" e o AD aceita: nunca permitir.
        if ($password === '' || self::normalizeLogin($login) !== $login) {
            throw AdAuthenticationException::invalidCredentials();
        }

        $conn = $this->connect();

        try {
            $upn = $login . '@' . $this->domain;
            if (!@ldap_bind($conn, $upn, $password)) {
                $errno = ldap_errno($conn);
                if ($errno === 49) {
                    // 49 = credenciais inválidas (inclui conta desativada, bloqueada ou senha expirada).
                    ldap_get_option($conn, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diag);
                    $this->logger->notice('AD: login recusado', ['login' => $login, 'diagnostico' => $diag]);
                    throw AdAuthenticationException::invalidCredentials();
                }
                throw AdAuthenticationException::unavailable(ldap_err2str($errno));
            }

            $user = $this->findUser($conn, $login);
            if ($user === null) {
                $this->logger->warning('AD: bind ok mas conta não encontrada na base', ['login' => $login]);
                throw AdAuthenticationException::invalidCredentials();
            }

            if (!$this->isMemberOfGroup($conn, $user->distinguishedName)) {
                $this->logger->notice('AD: login fora do grupo de acesso', ['login' => $login, 'grupo' => $this->group]);
                throw AdAuthenticationException::notInGroup($this->group);
            }

            $this->logger->info('AD: login aceito', ['login' => $login]);

            return $user;
        } finally {
            @ldap_unbind($conn);
        }
    }

    private function connect(): Connection
    {
        if (!$this->isEnabled()) {
            throw AdAuthenticationException::unavailable('integração desativada ou extensão ldap ausente');
        }

        // Opções de TLS são globais e precisam vir antes do ldap_connect.
        ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_HARD);
        if ($this->caFile !== '') {
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $this->caFile);
        }

        // Vários servidores separados por espaço: o OpenLDAP tenta em ordem.
        $conn = @ldap_connect($this->hosts);
        if ($conn === false) {
            throw AdAuthenticationException::unavailable('endereço inválido em AD_HOSTS');
        }

        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, $this->timeout);
        ldap_set_option($conn, LDAP_OPT_TIMELIMIT, $this->timeout);

        return $conn;
    }

    private function findUser(Connection $conn, string $login): ?AdUserData
    {
        $filter = sprintf(
            '(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s))',
            ldap_escape($login, '', LDAP_ESCAPE_FILTER),
        );
        $attrs = ['sAMAccountName', 'givenName', 'sn', 'displayName', 'mail'];

        $result = @ldap_search($conn, $this->baseDn, $filter, $attrs, 0, 2);
        if ($result === false) {
            throw AdAuthenticationException::unavailable(ldap_error($conn));
        }

        $entries = ldap_get_entries($conn, $result);
        if (($entries['count'] ?? 0) !== 1) {
            return null;
        }

        $e = $entries[0];
        $get = static fn (string $a): ?string => isset($e[strtolower($a)][0]) && $e[strtolower($a)][0] !== ''
            ? (string) $e[strtolower($a)][0]
            : null;

        return new AdUserData(
            login: mb_strtolower($get('sAMAccountName') ?? $login),
            distinguishedName: (string) $e['dn'],
            givenName: $get('givenName'),
            surname: $get('sn'),
            displayName: $get('displayName'),
            email: $get('mail'),
        );
    }

    private function isMemberOfGroup(Connection $conn, string $userDn): bool
    {
        $groupFilter = sprintf(
            '(&(objectClass=group)(sAMAccountName=%s))',
            ldap_escape($this->group, '', LDAP_ESCAPE_FILTER),
        );
        $result = @ldap_search($conn, $this->baseDn, $groupFilter, ['distinguishedName'], 0, 2);
        if ($result === false) {
            throw AdAuthenticationException::unavailable(ldap_error($conn));
        }
        $entries = ldap_get_entries($conn, $result);
        if (($entries['count'] ?? 0) !== 1) {
            $this->logger->error('AD: grupo de acesso não encontrado', ['grupo' => $this->group]);

            return false;
        }
        $groupDn = (string) $entries[0]['dn'];

        $memberFilter = sprintf('(memberOf:%s:=%s)', self::IN_CHAIN, ldap_escape($groupDn, '', LDAP_ESCAPE_FILTER));
        $read = @ldap_read($conn, $userDn, $memberFilter, ['dn']);
        if ($read === false) {
            // ldap_read devolve erro quando o filtro não casa em alguns servidores.
            return false;
        }

        return ldap_count_entries($conn, $read) === 1;
    }
}
