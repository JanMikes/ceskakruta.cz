<?php
declare(strict_types=1);

namespace CeskaKruta\Web\FormData;

use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Positive;

final class ChangeCartItemFormData
{
    #[NotBlank]
    public int $cartKey = 0;
    #[NotBlank]
    #[Positive]
    public null|float|int $quantity = 0;
    #[Length(max: 255)]
    public null|string $note = null;
    public null|bool $slice = null;
    public null|bool $pack = null;
}
