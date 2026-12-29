<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Security;

use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * Formats in the column `user.password` (varchar 100):
 *  - bcrypt of the password: every password set since 12/2026,
 *  - `bcrypt-md5:` + bcrypt of the salted MD5: an older password, wrapped at the next sign-in or by the command
 *    `app:passwords:wrap-md5`,
 *  - salted MD5: an older password that was not wrapped yet.
 */
readonly final class PasswordHasher implements PasswordHasherInterface
{
    public const string WRAPPED_MD5_PREFIX = 'bcrypt-md5:';
    public const string MD5_REGEX = '^[0-9a-f]{32}$';

    private NativePasswordHasher $bcrypt;

    public function __construct(
        #[\SensitiveParameter] private string $leadingSalt,
        #[\SensitiveParameter] private string $trailingSalt,
        int $cost,
    ) {
        // Handles also passwords over the 72 bytes that bcrypt reads
        $this->bcrypt = new NativePasswordHasher(cost: $cost, algorithm: \PASSWORD_BCRYPT);
    }

    public function hash(#[\SensitiveParameter] string $plainPassword): string
    {
        return $this->bcrypt->hash($plainPassword);
    }

    public function verify(#[\SensitiveParameter] string $hashedPassword, #[\SensitiveParameter] string $plainPassword): bool
    {
        if (self::isMd5($hashedPassword)) {
            $isValid = hash_equals($hashedPassword, $this->md5($plainPassword));

            if (!$isValid) {
                $this->takeTimeOfVerification();
            }

            return $isValid;
        }

        if (str_starts_with($hashedPassword, self::WRAPPED_MD5_PREFIX)) {
            return self::isWrapped($this->md5($plainPassword), $hashedPassword);
        }

        return $this->bcrypt->verify($hashedPassword, $plainPassword);
    }

    /**
     * Only MD5 is replaced. A bcrypt hash stays also when the cost changes: isSamePassword() could not recognise its
     * successor and would end the sessions of the user.
     */
    public function needsRehash(#[\SensitiveParameter] string $hashedPassword): bool
    {
        return self::isMd5($hashedPassword);
    }

    public function wrapMd5(#[\SensitiveParameter] string $md5): string
    {
        assert(self::isMd5($md5));

        return self::WRAPPED_MD5_PREFIX . $this->bcrypt->hash($md5);
    }

    /**
     * An answer without any hash to verify (unknown user, MD5) comes after the same time as the others.
     */
    public function takeTimeOfVerification(): void
    {
        $this->bcrypt->hash('no password');
    }

    /**
     * Whether the stored hash is the known one or its wrapped form, so the password was not changed meanwhile.
     */
    public static function isSamePassword(#[\SensitiveParameter] string $knownHash, #[\SensitiveParameter] string $storedHash): bool
    {
        return hash_equals($storedHash, $knownHash)
            || (self::isMd5($knownHash) && self::isWrapped($knownHash, $storedHash));
    }

    private static function isWrapped(string $md5, string $storedHash): bool
    {
        return str_starts_with($storedHash, self::WRAPPED_MD5_PREFIX)
            && password_verify($md5, substr($storedHash, strlen(self::WRAPPED_MD5_PREFIX)));
    }

    private static function isMd5(string $hash): bool
    {
        return preg_match('/' . self::MD5_REGEX . '/D', $hash) === 1;
    }

    private function md5(string $plainPassword): string
    {
        return md5($this->leadingSalt . $plainPassword . $this->trailingSalt);
    }
}
