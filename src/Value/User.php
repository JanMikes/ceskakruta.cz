<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value;

use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

readonly final class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    public function __construct(
        public int $id,
        public string $email,
        public string $password,
        /** @var array<string> */
        public array $roles,
        public null|string $name,
        public null|int $preferredPlaceId,
        public null|string $phone,
        public null|string $deliveryStreet,
        public null|string $deliveryCity,
        public null|string $deliveryZip,
        public bool $companyInvoicing,
        public null|string $companyName,
        public null|string $companyId,
        public null|string $companyVatId,
        public null|string $invoicingStreet,
        public null|string $invoicingCity,
        public null|string $invoicingZip,
        public bool $wholesaleAllowed,
        public bool $isCeskakruta,
    ) {
    }


    public function getRoles(): array
    {
        return $this->roles;
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        // Must match what UserProvider::loadUserByIdentifier() looks up (remember-me reloads the user by it)
        assert($this->email !== '');

        return $this->email;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function hasFilledDeliveryAddress(): bool
    {
        return $this->name !== null
            && $this->phone !== null
            && $this->deliveryStreet !== null
            && $this->deliveryCity !== null
            && $this->deliveryZip !== null;
    }
}
