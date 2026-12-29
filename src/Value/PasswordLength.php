<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value;

/**
 * Number of characters of a new password. The passwords that people already have can be shorter, they keep working.
 */
final class PasswordLength
{
    public const int MIN_CUSTOMER = 6;
    public const int MIN_ADMIN = 12;
    // Only a technical limit, far over the length of any passphrase
    public const int MAX = 200;
}
