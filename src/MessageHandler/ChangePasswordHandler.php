<?php

declare(strict_types=1);

namespace CeskaKruta\Web\MessageHandler;

use CeskaKruta\Web\Message\ChangePassword;
use CeskaKruta\Web\Services\PasswordResetTokenService;
use CeskaKruta\Web\Services\Security\SignIn;
use CeskaKruta\Web\Services\Security\UserProvider;
use CeskaKruta\Web\Services\UserService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChangePasswordHandler
{
    public function __construct(
        private UserProvider $userProvider,
        private SignIn $signIn,
        private UserService $userService,
        private PasswordResetTokenService $passwordResetTokenService,
    ) {
    }

    public function __invoke(ChangePassword $message): void
    {
        $this->userService->changePassword($message->email, $message->newPlainTextPassword);

        $user = $this->userProvider->loadUserByIdentifier($message->email);
        $this->passwordResetTokenService->invalidateAll($user->id);

        ($this->signIn)($user, 'main');
    }
}
