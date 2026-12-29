<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Security;

use CeskaKruta\Web\Value\User;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Session\SessionAuthenticationStrategyInterface;

/**
 * Signs the user in without the form: after the registration and after a change of the password. The session gets a new id
 * and keeps its content (cart), as at the ordinary sign-in.
 */
readonly final class SignIn
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private RequestStack $requestStack,
        private SessionAuthenticationStrategyInterface $sessionStrategy,
    ) {
    }

    /**
     * @param 'main'|'admin' $firewall the one of the current request
     */
    public function __invoke(User $user, string $firewall): void
    {
        $token = new UsernamePasswordToken($user, $firewall, $user->getRoles());
        $request = $this->requestStack->getMainRequest();
        assert($request !== null);

        $this->sessionStrategy->onAuthentication($request, $token);
        $this->tokenStorage->setToken($token);
    }
}
