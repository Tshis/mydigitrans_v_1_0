<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

class UserAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    public const LOGIN_ROUTE = 'security_login_index';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly EntityManagerInterface $em,
    ) {}

    public function authenticate(Request $request): Passport
    {
        $email = (string) $request->getPayload()->get('email', '');
        $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $email);

        return new Passport(
            new UserBadge($email),
            new PasswordCredentials((string) $request->getPayload()->get('password', '')),
            [new CsrfTokenBadge('authenticate', (string) $request->getPayload()->get('_csrf_token'))],
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        $user = $token->getUser();

        if ($targetPath = $this->getTargetPath($request->getSession(), $firewallName)) {
            $this->removeTargetPath($request->getSession(), $firewallName);

            // Ignorer les URLs techniques, logout ou login comme cible de redirection
            $path = (string) parse_url($targetPath, PHP_URL_PATH);
            if ('' !== $path && !str_starts_with($path, '/login') && !str_starts_with($path, '/logout') && !str_starts_with($path, '/_')) {
                return new RedirectResponse($targetPath);
            }
        }

        $route = match ($user instanceof User ? $user->getUserType() : null) {
            UserType::Platform => 'admin_platform_dashboard',
            UserType::Agency   => 'admin_agency_dashboard',
            UserType::Partner  => 'admin_partner_dashboard_index',
            default            => 'public_home',
        };

        return new RedirectResponse($this->urlGenerator->generate($route));
    }


    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate(self::LOGIN_ROUTE);
    }
}
