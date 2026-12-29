<?php

declare(strict_types=1);

namespace CeskaKruta\Web\FormData;

use CeskaKruta\Web\Value\PasswordLength;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The minimal length depends on the account, see the option `min_length` of ChangePasswordFormType.
 */
final class ChangePasswordFormData
{
    #[Assert\NotBlank]
    #[Assert\Length(max: PasswordLength::MAX)]
    public string $password = '';
}
