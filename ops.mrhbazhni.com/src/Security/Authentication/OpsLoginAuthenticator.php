<?php

declare(strict_types=1);

namespace App\Security\Authentication;

use App\Security\Identity\{OpsEmailCanonicalizer, OpsUserProvider, OpsUserStatus};
use App\Security\Password\OpsPasswordPolicy;
use App\Security\Session\OpsSessionLifetimeGuard;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\{AuthenticationException, BadCredentialsException, TooManyLoginAttemptsAuthenticationException, UserNotFoundException};
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\{Passport, Badge\CsrfTokenBadge, Badge\PasswordUpgradeBadge, Badge\UserBadge, Credentials\PasswordCredentials};

final class OpsLoginAuthenticator extends AbstractLoginFormAuthenticator
{
    public const FAILURE_MESSAGE = 'Identifiants incorrects ou accès indisponible.';
    public const FAILURE_SESSION_KEY = '_ops_login_failed';

    public function __construct(
        private readonly OpsUserProvider $provider,
        private readonly OpsEmailCanonicalizer $canonicalizer,
        private readonly OpsPasswordPolicy $passwordPolicy,
        private readonly OpsPasswordCostEqualizer $costEqualizer,
        private readonly OpsSessionLifetimeGuard $lifetimeGuard,
        private readonly AuthenticationSuccessHandlerInterface $successHandler,
        #[Autowire(service: 'monolog.logger.ops_security')] private readonly LoggerInterface $logger,
    ) {}

    public function supports(Request $request): bool
    {
        return $request->isMethod('POST') && $request->attributes->get('_route') === 'ops_login';
    }

    public function authenticate(Request $request): Passport
    {
        if ($request->getContentTypeFormat() !== 'form') {
            throw new BadCredentialsException();
        }
        $fields = $request->request->all();
        $email = is_string($fields['email'] ?? null) ? $fields['email'] : '';
        $password = is_string($fields['password'] ?? null) ? $fields['password'] : '';
        $csrf = is_string($fields['_csrf_token'] ?? null) ? $fields['_csrf_token'] : '';
        try {
            $identifier = $this->canonicalizer->canonicalize($email);
        } catch (\InvalidArgumentException) {
            $identifier = 'invalid-ops-identifier';
        }
        $validPasswordInput = true;
        try {
            $normalized = $this->passwordPolicy->normalize($password);
        } catch (\InvalidArgumentException) {
            $normalized = '';
            $validPasswordInput = false;
        }

        // The loader is deferred until Symfony has checked throttling and CSRF.
        $badge = new UserBadge($identifier, function (string $identifier) use ($validPasswordInput) {
            if (!$validPasswordInput) {
                $this->costEqualizer->consume();
                throw new BadCredentialsException();
            }
            try {
                $user = $this->provider->loadUserByIdentifier($identifier);
            } catch (UserNotFoundException) {
                $this->costEqualizer->consume();
                throw new BadCredentialsException();
            }
            if ($user->status !== OpsUserStatus::ACTIVE) {
                $this->costEqualizer->consume();
            }

            return $user;
        });

        return new Passport($badge, new PasswordCredentials($normalized), [
            new CsrfTokenBadge('authenticate', $csrf),
            // A custom UserBadge loader cannot be auto-discovered as our upgrader.
            new PasswordUpgradeBadge($normalized, $this->provider),
        ]);
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        $request->getSession()->remove(self::FAILURE_SESSION_KEY);
        $this->lifetimeGuard->beginAuthenticatedSession($request->getSession());
        $this->logger->info('ops.primary_authentication_succeeded');

        return $this->successHandler->onAuthenticationSuccess($request, $token);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $request->getSession()->set(self::FAILURE_SESSION_KEY, true);
        $this->logger->info($exception instanceof TooManyLoginAttemptsAuthenticationException
            ? 'ops.primary_authentication_throttled' : 'ops.primary_authentication_failed');

        return new RedirectResponse('/login');
    }

    protected function getLoginUrl(Request $request): string
    {
        return '/login';
    }
}
