<?php

declare(strict_types=1);

namespace CeskaKruta\Web\FormData;

use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Sequentially;

final class OrderFormData
{
    public function __construct(
        #[NotBlank]
        #[Length(max: 255)]
        public string $name = '',

        #[NotBlank]
        #[Sequentially([
            new Email(),
            // The mailer refuses "jan.@seznam.cz", which the check above (the one of browsers) lets through
            new Email(mode: Email::VALIDATION_MODE_STRICT),
        ])]
        // Column of the newsletter subscription (the one of the order takes 255)
        #[Length(max: 200)]
        public string $email = '',

        #[NotBlank]
        #[Regex(
            pattern: '/^\+?\d+(?:\s?\d+)*$/',
            message: 'Telefonní číslo musí mít formát "+420123456789".',
        )]
        #[Length(max: 255)]
        public string $phone = '',

        public null|bool $payByCard = null,
        public null|string $note = null,
        public bool $subscribeToNewsletter = false,
    ) {
    }
}
