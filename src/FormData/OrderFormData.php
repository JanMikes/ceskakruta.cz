<?php

declare(strict_types=1);

namespace CeskaKruta\Web\FormData;

use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

final class OrderFormData
{
    public function __construct(
        #[NotBlank]
        #[Length(max: 255)]
        public string $name = '',

        #[NotBlank]
        #[Email]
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
