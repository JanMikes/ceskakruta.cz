<?php

declare(strict_types=1);

namespace CeskaKruta\Web\MessageHandler;

use CeskaKruta\Web\Exceptions\InvalidResetPasswordToken;
use CeskaKruta\Web\Exceptions\UserNotRegistered;
use CeskaKruta\Web\Message\ResetPassword;
use CeskaKruta\Web\Services\PasswordResetTokenService;
use CeskaKruta\Web\Services\Security\SignIn;
use CeskaKruta\Web\Services\Security\UserProvider;
use CeskaKruta\Web\Services\UserService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ResetPasswordHandler
{
    public function __construct(
        private UserProvider $userProvider,
        private SignIn $signIn,
        private UserService $userService,
        private PasswordResetTokenService $passwordResetTokenService,
    ) {
    }

    /**
     * @throws InvalidResetPasswordToken
     * @throws UserNotRegistered
     */
    public function __invoke(ResetPassword $message): void
    {
        $userId = $this->passwordResetTokenService->getUserId($message->tokenHash);
        $email = $this->userService->getEmailById($userId);

        $this->userService->changePassword($email, $message->newPlainTextPassword);

        $this->passwordResetTokenService->invalidateAll($userId);

        // Manually log in the user
        $user = $this->userProvider->loadUserByIdentifier($email);
        ($this->signIn)($user, 'main');
    }
}
