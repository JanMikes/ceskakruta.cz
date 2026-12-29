<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value;

/**
 * Numbers of accounts by the format of the stored password, see PasswordHasher.
 */
readonly final class PasswordFormats
{
    public function __construct(
        public int $md5,
        public int $wrappedMd5,
        public int $bcrypt,
        // Nobody can sign in with it
        public int $other,
    ) {
    }
}
