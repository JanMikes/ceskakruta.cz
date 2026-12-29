<?php

declare(strict_types=1);

namespace CeskaKruta\Web\FormData;

use CeskaKruta\Web\Value\PasswordLength;
use Symfony\Component\Validator\Constraints as Assert;

final class RegistrationFormData
{
    // The same lengths as in the order (OrderFormData)
    #[Assert\Length(max: 64)]
    public ?string $name = null;

    #[Assert\NotBlank]
    #[Assert\Sequentially([
        new Assert\Email(),
        // The mailer refuses "jan.@seznam.cz", which the check above (the one of browsers) lets through
        new Assert\Email(mode: Assert\Email::VALIDATION_MODE_STRICT),
    ])]
    #[Assert\Length(max: 98)]
    public string $email = '';

    #[Assert\Length(max: 40)]
    public ?string $phone = null;

    #[Assert\NotBlank]
    #[Assert\Length(min: PasswordLength::MIN_CUSTOMER, max: PasswordLength::MAX)]
    public string $password = '';
}
