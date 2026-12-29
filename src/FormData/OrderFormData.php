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
    // Nothing limits the text, only so that it can be read
    public const int NOTE_LENGTH = 1000;

    // Pohoda takes 64 characters in the name and the street, 45 in the city, 40 in the phone and 98 in the e-mail
    public function __construct(
        #[NotBlank]
        #[Length(max: 64)]
        public string $name = '',

        #[NotBlank]
        #[Sequentially([
            new Email(),
            // The mailer refuses "jan.@seznam.cz", which the check above (the one of browsers) lets through
            new Email(mode: Email::VALIDATION_MODE_STRICT),
        ])]
        #[Length(max: 98)]
        public string $email = '',

        #[NotBlank]
        #[Regex(
            pattern: '/^\+?\d+(?:\s?\d+)*$/',
            message: 'Telefonní číslo musí mít formát "+420123456789".',
        )]
        #[Length(max: 40)]
        public string $phone = '',

        public null|bool $payByCard = null,
        #[Length(max: self::NOTE_LENGTH)]
        public null|string $note = null,
        public bool $subscribeToNewsletter = false,
    ) {
    }
}
