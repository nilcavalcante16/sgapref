<?php

declare(strict_types=1);

namespace App\Security\ActiveDirectory;

use App\Entity\Usuario;
use App\Repository\UsuarioRepository;
use App\Service\UsuarioService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Cria e atualiza no SGA os usuários que entram pelo Active Directory.
 *
 * Usuários do AD são marcados com o metadado "auth.origem" = "ad" e recebem
 * uma senha local aleatória (inutilizável): só entram pelo AD.
 */
class AdUserProvisioner
{
    public const META_ORIGEM = 'auth.origem';
    public const ORIGEM_AD = 'ad';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UsuarioRepository $usuarioRepository,
        private readonly UsuarioService $usuarioService,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isAdUser(Usuario $usuario): bool
    {
        if ($usuario->getId() === null) {
            return false;
        }

        return $this->usuarioService->meta($usuario, self::META_ORIGEM)?->getValue() === self::ORIGEM_AD;
    }

    public function provision(AdUserData $data): Usuario
    {
        $usuario = $this->usuarioRepository->findOneByLogin($data->login);
        $novo = !$usuario instanceof Usuario;

        // Nunca "adotar" uma conta local (ex.: admin) por ter o mesmo login no AD.
        if (!$novo && !$this->isAdUser($usuario)) {
            $this->logger->warning('AD: login coincide com usuário local; acesso pelo AD negado', ['login' => $data->login]);
            throw AdAuthenticationException::invalidCredentials();
        }

        if ($novo) {
            $usuario = (new Usuario())
                ->setLogin($data->login)
                ->setAlgorithm('bcrypt')
                ->setSalt(null)
                ->setAdmin(false)
                ->setAtivo(true);
            $usuario->setSenha($this->passwordHasher->hashPassword($usuario, bin2hex(random_bytes(32))));
        }

        [$nome, $sobrenome] = $this->splitName($data);
        $usuario
            ->setNome($nome)
            ->setSobrenome($sobrenome)
            ->setEmail($data->email !== null ? mb_substr($data->email, 0, 150) : $usuario->getEmail());

        $this->em->persist($usuario);
        $this->em->flush();

        if ($novo) {
            $this->usuarioService->meta($usuario, self::META_ORIGEM, self::ORIGEM_AD);
            $this->logger->info('AD: usuário criado no SGA', ['login' => $data->login]);
        }

        return $usuario;
    }

    /** @return array{string, string} */
    private function splitName(AdUserData $data): array
    {
        $nome = $data->givenName;
        $sobrenome = $data->surname;

        if ($nome === null && $data->displayName !== null) {
            $partes = preg_split('/\s+/', trim($data->displayName), 2) ?: [];
            $nome = $partes[0] ?? null;
            $sobrenome ??= $partes[1] ?? null;
        }

        return [
            mb_substr($nome ?? $data->login, 0, 20),
            mb_substr($sobrenome ?? '', 0, 100),
        ];
    }
}
