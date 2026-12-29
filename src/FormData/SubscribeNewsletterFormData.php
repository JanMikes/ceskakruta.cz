<?php
declare(strict_types=1);

namespace CeskaKruta\Web\FormData;

use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

final class SubscribeNewsletterFormData
{
    #[NotBlank]
    #[Email]
    #[Length(max: 200)]
    public string $email = '';
}
