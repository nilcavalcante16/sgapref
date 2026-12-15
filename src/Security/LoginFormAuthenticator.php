<?php

declare(strict_types=1);

/*
 * This file is part of the NovoSGA project.
 *
 * (c) Rogerio Lino <rogeriolino@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Security;

use App\Entity\Usuario;
use App\Repository\UsuarioRepository;
use App\Security\ActiveDirectory\AdAuthenticationException;
use App\Security\ActiveDirectory\AdClient;
use App\Security\ActiveDirectory\AdUserProvisioner;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * LoginFormAuthenticator.
 *
 * Usuários locais (ex.: admin) entram com a senha do banco. Os demais são
 * autenticados no Active Directory e, se forem membros do grupo de acesso,
 * criados/atualizados automaticamente no SGA.
 *
 * @author Rogerio Lino <rogeriolino@gmail.com>
 */
class LoginFormAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    public const LOGIN_ROUTE = 'app_login';
    public const DEFAULT_ROUTE = 'home';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly UsuarioRepository $usuarioRepository,
        private readonly AdClient $adClient,
        private readonly AdUserProvisioner $adUserProvisioner,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    public function authenticate(Request $request): Passport
    {
        $username = (string) $request->request->get('username', '');
        $password = (string) $request->request->get('password', '');
        $csrfToken = (string) $request->request->get('_csrf_token');

        $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $username);

        $badges = [
            new CsrfTokenBadge('authenticate', $csrfToken),
            new RememberMeBadge(),
        ];

        // Procura pelo login como digitado e pelo login normalizado
        // ("DOMINIO\fulano" e "fulano@dominio" viram "fulano").
        $login = AdClient::normalizeLogin($username);
        $local = $this->usuarioRepository->findOneByLogin($username);
        if (!$local instanceof Usuario && $login !== null) {
            $local = $this->usuarioRepository->findOneByLogin($login);
        }

        $useAd = $this->adClient->isEnabled()
            && (!$local instanceof Usuario || $this->adUserProvisioner->isAdUser($local));

        if (!$useAd) {
            // Usuário local (ex.: admin): só a senha do banco vale.
            $identifier = $local instanceof Usuario ? (string) $local->getLogin() : $username;

            return new Passport(new UserBadge($identifier), new PasswordCredentials($password), $badges);
        }

        // O CSRF é conferido antes de falar com o AD.
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('authenticate', $csrfToken))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        if ($login === null || $password === '') {
            throw new BadCredentialsException();
        }

        try {
            $data = $this->adClient->authenticate($login, $password);
            $usuario = $this->adUserProvisioner->provision($data);
        } catch (AdAuthenticationException $e) {
            if ($e->getCode() === AdAuthenticationException::INVALID_CREDENTIALS) {
                throw new BadCredentialsException('', 0, $e);
            }
            throw new CustomUserMessageAuthenticationException($e->getMessage(), [], 0, $e);
        }

        return new SelfValidatingPassport(new UserBadge((string) $usuario->getLogin()), $badges);
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        if ($targetPath = $this->getTargetPath($request->getSession(), $firewallName)) {
            return new RedirectResponse($targetPath);
        }

        return new RedirectResponse($this->urlGenerator->generate(self::DEFAULT_ROUTE));
    }

    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate(self::LOGIN_ROUTE);
    }
}
