<?php

declare(strict_types=1);

namespace App\Security\ActiveDirectory;

/**
 * Dados de um usuário lidos do Active Directory após o login.
 */
final readonly class AdUserData
{
    public function __construct(
        public string $login,
        public string $distinguishedName,
        public ?string $givenName,
        public ?string $surname,
        public ?string $displayName,
        public ?string $email,
    ) {
    }
}
