<?php

declare(strict_types=1);

namespace CeskaKruta\Web\FormData\Admin;

use CeskaKruta\Web\Value\PasswordLength;
use Symfony\Component\Security\Core\Validator\Constraints as SecurityAssert;
use Symfony\Component\Validator\Constraints as Assert;

final class ChangePasswordFormData
{
    #[Assert\NotBlank]
    #[Assert\Length(min: 4)]
    #[SecurityAssert\UserPassword(message: 'Bylo zadáno chybné staré heslo!')]
    public string $oldPassword = '';

    #[Assert\NotBlank]
    #[Assert\Length(min: PasswordLength::MIN_ADMIN, max: PasswordLength::MAX)]
    public string $newPassword = '';
}
