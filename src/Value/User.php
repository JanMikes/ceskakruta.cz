<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value;

use CeskaKruta\Web\Services\Security\PasswordHasher;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Serialized in the sessions: a new property would be missing in the older ones.
 */
final class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public private(set) string $password,
        /** @var array<string> */
        public readonly array $roles,
        public readonly null|string $name,
        public readonly null|int $preferredPlaceId,
        public readonly null|string $phone,
        public readonly null|string $deliveryStreet,
        public readonly null|string $deliveryCity,
        public readonly null|string $deliveryZip,
        public readonly bool $companyInvoicing,
        public readonly null|string $companyName,
        public readonly null|string $companyId,
        public readonly null|string $companyVatId,
        public readonly null|string $invoicingStreet,
        public readonly null|string $invoicingCity,
        public readonly null|string $invoicingZip,
        public readonly bool $wholesaleAllowed,
        public readonly bool $isCeskakruta,
    ) {
    }

    public function getRoles(): array
    {
        return $this->roles;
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

    /**
     * The same password in another format, see UserProvider::upgradePassword()
     */
    public function useUpgradedHash(#[\SensitiveParameter] string $hash): void
    {
        $this->password = $hash;
    }

    /**
     * Compares the user of the session with the current one, a difference ends the session. The same as Symfony does without
     * this method, only a change of the format of the password is not a change of the password.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $user->getUserIdentifier() === $this->getUserIdentifier()
            && array_diff($user->roles, $this->roles) === []
            && array_diff($this->roles, $user->roles) === []
            && PasswordHasher::isSamePassword(knownHash: $this->password, storedHash: $user->password);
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
