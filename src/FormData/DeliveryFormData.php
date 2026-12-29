<?php

declare(strict_types=1);

namespace CeskaKruta\Web\FormData;

use CeskaKruta\Web\Value\Address;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

final class DeliveryFormData
{
    // Lengths of the street and the city that Pohoda takes
    #[NotBlank]
    #[Regex(
        pattern: '/.*\s\d+.*/',
        message: 'Ulice musí obsahovat číslo popisné.'
    )]
    #[Length(max: 64)]
    public string $street = '';

    #[NotBlank]
    #[Length(max: 45)]
    public string $city = '';

    #[NotBlank]
    #[Regex(
        pattern: '/^(\d{3} \d{2})$|^(\d{5})$/',
        message: 'Číslo popísné musí být ve formátu "123 45" nebo "12345".'
    )]
    #[Length(max: 255)]
    public string $postalCode = '';

    public static function fromAddress(null|Address $address): self
    {
        $self = new self();

        if ($address !== null) {
            $self->street = $address->street;
            $self->city = $address->city;
            $self->postalCode = $address->postalCode;
        }

        return $self;
    }
}
