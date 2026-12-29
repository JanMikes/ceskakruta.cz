<?php

declare(strict_types=1);

namespace CeskaKruta\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

final class RegistrationFormData
{
    #[Assert\Length(max: 100)]
    public ?string $name = null;

    #[Assert\NotBlank]
    #[Assert\Sequentially([
        new Assert\Email(),
        // The mailer refuses "jan.@seznam.cz", which the check above (the one of browsers) lets through
        new Assert\Email(mode: Assert\Email::VALIDATION_MODE_STRICT),
    ])]
    #[Assert\Length(max: 100)]
    public string $email = '';

    #[Assert\Length(max: 255)]
    public ?string $phone = null;

    #[Assert\NotBlank]
    #[Assert\Length(min: 6)]
    public string $password = '';
}
