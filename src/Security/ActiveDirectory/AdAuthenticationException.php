<?php

declare(strict_types=1);

namespace App\Security\ActiveDirectory;

use RuntimeException;

/**
 * Falha ao autenticar no Active Directory.
 */
final class AdAuthenticationException extends RuntimeException
{
    public const INVALID_CREDENTIALS = 1;
    public const NOT_IN_GROUP = 2;
    public const UNAVAILABLE = 3;

    public static function invalidCredentials(): self
    {
        return new self('Usuário ou senha inválidos.', self::INVALID_CREDENTIALS);
    }

    public static function notInGroup(string $group): self
    {
        return new self(sprintf('Usuário sem permissão de acesso ao SGA (grupo %s).', $group), self::NOT_IN_GROUP);
    }

    public static function unavailable(string $detail): self
    {
        return new self('Não foi possível contatar o servidor de autenticação (AD): ' . $detail, self::UNAVAILABLE);
    }
}
