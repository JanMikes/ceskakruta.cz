<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Unit\Security;

use CeskaKruta\Web\Services\Security\PasswordHasher;
use CeskaKruta\Web\Value\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PasswordHasherTest extends TestCase
{
    private const string PASSWORD = 'Žluťoučký kůň 1';

    private PasswordHasher $hasher;

    protected function setUp(): void
    {
        $this->hasher = new PasswordHasher('salt1', 'salt2', 4);
    }

    public function testVerifiesAllThreeFormats(): void
    {
        $md5 = md5('salt1' . self::PASSWORD . 'salt2');
        $wrapped = $this->hasher->wrapMd5($md5);
        $bcrypt = $this->hasher->hash(self::PASSWORD);

        self::assertStringStartsWith('bcrypt-md5:$2y$', $wrapped);
        self::assertStringStartsWith('$2y$', $bcrypt);

        foreach ([$md5, $wrapped, $bcrypt] as $hash) {
            self::assertTrue($this->hasher->verify($hash, self::PASSWORD));
            self::assertFalse($this->hasher->verify($hash, 'žluťoučký kůň 1'));
            self::assertFalse($this->hasher->verify($hash, ''));
            // The stored value itself is not a password
            self::assertFalse($this->hasher->verify($hash, $hash));
            self::assertFalse($this->hasher->verify($hash, $md5));
            self::assertLessThanOrEqual(100, strlen($hash));
        }

        self::assertTrue($this->hasher->needsRehash($md5));
        self::assertFalse($this->hasher->needsRehash($wrapped));
        self::assertFalse($this->hasher->needsRehash($bcrypt));
    }

    public function testCostDoesNotMatterForExistingHashes(): void
    {
        $hash = (new PasswordHasher('salt1', 'salt2', 5))->hash(self::PASSWORD);

        self::assertTrue($this->hasher->verify($hash, self::PASSWORD));
        self::assertFalse($this->hasher->needsRehash($hash));
    }

    #[DataProvider('longPasswords')]
    public function testEveryCharacterOfALongPasswordCounts(string $password, string $similar): void
    {
        $hash = $this->hasher->hash($password);

        self::assertTrue($this->hasher->verify($hash, $password));
        self::assertFalse($this->hasher->verify($hash, $similar));
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function longPasswords(): \Generator
    {
        yield '72 and 73 bytes' => [str_repeat('a', 72), str_repeat('a', 73)];
        yield 'difference after 72 bytes' => [str_repeat('a', 80) . 'b', str_repeat('a', 80) . 'c'];
        yield 'the longest allowed one' => [str_repeat('ž', 199) . 'a', str_repeat('ž', 199) . 'b'];
        yield 'NUL character' => ["abcdef\0ghi", "abcdef\0jkl"];
    }

    #[DataProvider('unusableHashes')]
    public function testUnusableHashIsNoPassword(string $hash): void
    {
        self::assertFalse($this->hasher->verify($hash, 'x'));
        self::assertFalse($this->hasher->verify($hash, ''));
        self::assertFalse($this->hasher->needsRehash($hash));
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function unusableHashes(): \Generator
    {
        yield 'empty' => [''];
        yield 'plain text' => ['x'];
        yield 'only the prefix' => ['bcrypt-md5:'];
        yield 'MD5 in upper case' => [strtoupper(md5('salt1xsalt2'))];
    }

    public function testOnlyTheWrappedFormOfTheSameHashIsTheSamePassword(): void
    {
        $md5 = md5('salt1' . self::PASSWORD . 'salt2');
        $wrapped = $this->hasher->wrapMd5($md5);
        $bcrypt = $this->hasher->hash(self::PASSWORD);

        foreach ([$md5, $wrapped, $bcrypt] as $hash) {
            self::assertTrue(PasswordHasher::isSamePassword($hash, $hash));
        }
        self::assertTrue(PasswordHasher::isSamePassword(knownHash: $md5, storedHash: $wrapped));

        self::assertFalse(PasswordHasher::isSamePassword($md5, $this->hasher->wrapMd5(md5('other'))));
        self::assertFalse(PasswordHasher::isSamePassword($md5, md5('other')));
        self::assertFalse(PasswordHasher::isSamePassword($md5, $bcrypt), 'The same password set again is a change.');
        self::assertFalse(PasswordHasher::isSamePassword($wrapped, $md5));
        self::assertFalse(PasswordHasher::isSamePassword($wrapped, $this->hasher->hash($md5)));
        self::assertFalse(PasswordHasher::isSamePassword('', $wrapped));
    }

    /**
     * Failed verification of MD5 takes as long as the one of bcrypt.
     */
    public function testWrongPasswordTakesTheSameTimeForMd5(): void
    {
        $hasher = new PasswordHasher('salt1', 'salt2', 10);
        $start = hrtime(true);
        $hasher->hash('x');
        $oneHash = hrtime(true) - $start;

        $start = hrtime(true);
        $hasher->verify(md5('x'), 'wrong');

        self::assertGreaterThan($oneHash / 5, hrtime(true) - $start);
    }

    public function testUserFromASessionOfThePreviousVersion(): void
    {
        $user = unserialize('O:25:"CeskaKruta\Web\Value\User":19:{s:2:"id";i:2;s:5:"email";s:21:"customer@example.test";s:8:"password";s:32:"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";s:5:"roles";a:1:{i:0;s:9:"ROLE_USER";}s:4:"name";N;s:16:"preferredPlaceId";N;s:5:"phone";N;s:14:"deliveryStreet";N;s:12:"deliveryCity";N;s:11:"deliveryZip";N;s:16:"companyInvoicing";b:0;s:11:"companyName";N;s:9:"companyId";N;s:12:"companyVatId";N;s:15:"invoicingStreet";N;s:13:"invoicingCity";N;s:12:"invoicingZip";N;s:16:"wholesaleAllowed";b:0;s:12:"isCeskakruta";b:0;}');

        self::assertInstanceOf(User::class, $user);
        self::assertTrue($user->isEqualTo(clone $user));

        $upgraded = clone $user;
        $upgraded->useUpgradedHash($this->hasher->wrapMd5(str_repeat('a', 32)));
        self::assertTrue($user->isEqualTo($upgraded));
        self::assertFalse($upgraded->isEqualTo($user));
    }
}
