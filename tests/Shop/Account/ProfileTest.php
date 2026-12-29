<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Account;

use CeskaKruta\Web\Tests\Support\HttpMock;
use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ProfileTest extends ShopWebTestCase
{
    private const VALUES = [
        'name' => 'Žofie Nová',
        'phone' => '+420777000222',
        'deliveryStreet' => 'Krátká 3',
        'deliveryCity' => 'Ostrava',
        'deliveryZip' => '700 30',
        'companyInvoicing' => true,
        'companyName' => 'Nová s.r.o.',
        'companyId' => '12345678',
        'companyVatId' => 'CZ12345678',
        'invoicingStreet' => 'Úřední 1',
        'invoicingCity' => 'Brno',
        'invoicingZip' => '60200',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->login();
    }

    public function testEditsProfile(): void
    {
        $this->submitProfile(self::VALUES);

        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        $crawler = $this->client->followRedirect();
        $this->assertFlash('success', 'Údaje upraveny');
        $page = self::text($crawler->filter('section table'));
        self::assertStringContainsString('Krátká 3, Ostrava 700 30', $page);
        self::assertStringContainsString('Nová s.r.o. (12345678) Úřední 1, Brno 60200', $page);

        self::assertSame([
            'name' => 'Žofie Nová',
            'email' => self::CUSTOMER_EMAIL,
            'preferred_place_id' => self::PLACE_SHOP, // not in the form, kept
            'phone' => '+420777000222',
            'company_name' => 'Nová s.r.o.',
            'company_id' => '12345678',
            'company_vat_id' => 'CZ12345678',
            'delivery_street' => 'Krátká 3',
            'delivery_city' => 'Ostrava',
            'delivery_zip' => '700 30', // saved with the space
            'company_invoicing' => 1,
            'invoicing_street' => 'Úřední 1',
            'invoicing_city' => 'Brno',
            'invoicing_zip' => '60200',
        ], $this->profile());
    }

    public function testEmptyValuesAreSavedAsNull(): void
    {
        $this->submitProfile(self::VALUES);

        $this->submitProfile(array_map(static fn (string|bool $value): string|bool => is_bool($value) ? false : '', self::VALUES));

        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        $profile = $this->profile();
        self::assertSame(0, $profile['company_invoicing']);
        self::assertSame(['email', 'preferred_place_id', 'company_invoicing'], array_keys(array_filter($profile, static fn (mixed $value): bool => $value !== null)));
    }

    #[DataProvider('invalidValues')]
    public function testValidation(string $field, string $value, string $message): void
    {
        $before = $this->profile();

        $this->submitProfile([$field => $value] + self::VALUES);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($message, self::text($this->client->getCrawler()->filter('form[name="user_info_form"]')));
        self::assertSame($before, $this->profile());
    }

    /**
     * @return \Generator<string, array{string, string, string}>
     */
    public static function invalidValues(): \Generator
    {
        yield 'street without number' => ['deliveryStreet', 'Krátká', 'Ulice musí obsahovat číslo popisné.'];
        yield 'short postal code' => ['deliveryZip', '7003', 'musí být ve formátu "123 45" nebo "12345"'];
        yield 'invoicing postal code' => ['invoicingZip', '602 0', 'musí být ve formátu "123 45" nebo "12345"'];
    }

    /**
     * SUSPECTED BUG: the profile is updated by e-mail, so all accounts with the address (also deleted ones) are changed.
     */
    public function testEditChangesAllAccountsWithTheEmail(): void
    {
        $deleted = $this->insert('user', ['email' => 'Customer@Example.test', 'password' => 'x', 'name' => 'Starý účet', 'del_flag' => 1]);
        $other = $this->insert('user', ['email' => 'other@example.test', 'password' => 'x', 'name' => 'Jiný účet']);

        $this->submitProfile(self::VALUES);

        self::assertSame('Žofie Nová', $this->fetchRow('user', $deleted)['name']);
        self::assertSame('Jiný účet', $this->fetchRow('user', $other)['name']);
    }

    public function testChangesPasswordAndStaysLoggedIn(): void
    {
        $token = $this->insert('password_reset_token', ['user_id' => self::CUSTOMER_ID, 'token' => 'otevreny', 'valid_until' => (new \DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s')]);
        $this->changePassword('12345');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->fetchRow('password_reset_token', $token)['active_flag']);

        $this->changePassword('nove-heslo');
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        $this->client->followRedirect();
        $this->assertFlash('success', 'Heslo změněno');
        $this->assertNewPassword('nove-heslo', self::CUSTOMER_ID);
        self::assertSame(0, $this->fetchRow('password_reset_token', $token)['active_flag'], 'The links from forgotten password stop working.');

        $this->client->request('GET', '/logout');
        $this->login(password: 'nove-heslo');
        $this->assertLoggedInAs(self::CUSTOMER_EMAIL);
    }

    #[DataProvider('wrongCurrentPasswords')]
    public function testCurrentPasswordIsNeededForTheChange(string $currentPassword): void
    {
        $before = $this->fetchRow('user', self::CUSTOMER_ID)['password'];

        $this->changePassword('nove-heslo', $currentPassword);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Současné heslo není správné.', self::text($this->client->getCrawler()->filter('form[name="change_password_form"]')));
        self::assertSame($before, $this->fetchRow('user', self::CUSTOMER_ID)['password']);
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function wrongCurrentPasswords(): \Generator
    {
        yield 'wrong' => ['Customer-password'];
        yield 'empty' => [''];
    }

    public function testChangedPasswordChangesTheSessionId(): void
    {
        $before = $this->sessionId();

        $this->changePassword('nove-heslo');

        self::assertNotSame($before, $this->sessionId());
    }

    public function testAdminNeedsALongerPasswordAlsoInTheShop(): void
    {
        $this->insert('user', ['email' => 'Customer@example.test', 'password' => 'x', 'is_admin' => 1]);

        $this->changePassword('jedenact-11');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Musí obsahovat minimálně 12 znaků.', self::text($this->client->getCrawler()->filter('form[name="change_password_form"]')));

        $this->changePassword('dvanact-1212');
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
    }

    /**
     * The "load from ARES" button saves the form and replaces the company name and address by those of the register.
     *
     * SUSPECTED BUG: the city is "{city part of the city} - {village part}", the name of the city itself (`nazevObce`) is
     * not used. Outside of the big cities the first one is empty, so the city begins with " - ".
     */
    public function testLoadsCompanyFromAres(): void
    {
        HttpMock::queue(new MockResponse((string) json_encode([
            'ico' => '87654321',
            'obchodniJmeno' => 'Krůtí farma a.s.',
            'pravniForma' => '121',
            'datumVzniku' => '2010-01-01',
            'sidlo' => [
                'psc' => 73532,
                'nazevUlice' => 'Polní',
                'cisloDomovni' => 12,
                'nazevObce' => 'Rychvald',
                'nazevCastiObce' => 'Rychvald',
            ],
        ]), ['response_headers' => ['content-type' => 'application/json']]));

        $this->submitProfile(['companyId' => '87654321'] + self::VALUES, action: 'load_ares');

        $this->assertRedirectsTo('/uzivatel/upravit-muj-ucet');
        $this->client->followRedirect();
        $this->assertFlash('success', 'Údaje načteny z ARES a uloženy');
        self::assertSame([
            'name' => 'Žofie Nová',
            'company_name' => 'Krůtí farma a.s.',
            'company_id' => '87654321',
            'company_vat_id' => null, // no VAT id in ARES deletes the typed one
            'invoicing_street' => 'Polní 12',
            'invoicing_city' => ' - Rychvald',
            'invoicing_zip' => '73532',
        ], self::only($this->profile(), 'name', 'company_name', 'company_id', 'company_vat_id', 'invoicing_street', 'invoicing_city', 'invoicing_zip'));

        $requests = HttpMock::requests();
        self::assertCount(1, $requests);
        self::assertStringEndsWith('/ekonomicke-subjekty/87654321', $requests[0]['url']);
    }

    /**
     * SUSPECTED BUG: the message says the other data were saved, but they are not. The handler saves them and then throws
     * the exception again, which rolls back the transaction of the command bus (`doctrine_transaction`).
     */
    #[DataProvider('aresFailures')]
    public function testAresFailureLosesTheTypedValues(int $status, string $message): void
    {
        $before = $this->profile();
        HttpMock::queue(new MockResponse('{"kod":"CHYBA"}', ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]));

        $this->submitProfile(self::VALUES, action: 'load_ares');

        $this->assertRedirectsTo('/uzivatel/upravit-muj-ucet');
        $this->client->followRedirect();
        $this->assertFlash('warning', $message);
        self::assertSame($before, $this->profile());
    }

    /**
     * @return \Generator<string, array{int, string}>
     */
    public static function aresFailures(): \Generator
    {
        yield 'unknown company' => [404, 'Zadané IČ nebylo v ARES nalezeno. Ostatní údaje uloženy'];
        yield 'ARES is down' => [503, 'Ostatní údaje uloženy'];
    }

    /**
     * SUSPECTED BUG: an empty password ends with an error 500 instead of a message (null into a string property).
     */
    public function testEmptyNewPasswordIsAnError(): void
    {
        $this->changePassword('');

        self::assertResponseStatusCodeSame(500);
    }

    /**
     * @param array<string, string|bool> $values
     */
    private function submitProfile(array $values, string $action = 'save'): void
    {
        $crawler = $this->client->request('GET', '/uzivatel/upravit-muj-ucet');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="user_info_form"]')->form();

        $fields = [];
        foreach ($values as $name => $value) {
            $fields['user_info_form[' . $name . ']'] = $value;
        }
        $form->setValues($fields);

        $this->client->request('POST', '/uzivatel/upravit-muj-ucet', $form->getPhpValues() + ['action' => $action]);
    }

    private function changePassword(string $password, string $currentPassword = self::CUSTOMER_PASSWORD): void
    {
        $crawler = $this->client->request('GET', '/uzivatel/zmena-hesla');
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="change_password_form"]')->form(), [
            'change_password_form[current_password]' => $currentPassword,
            'change_password_form[password]' => $password,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(): array
    {
        return self::only(
            $this->fetchRow('user', self::CUSTOMER_ID),
            'name', 'email', 'preferred_place_id', 'phone', 'company_name', 'company_id', 'company_vat_id',
            'delivery_street', 'delivery_city', 'delivery_zip', 'company_invoicing', 'invoicing_street', 'invoicing_city', 'invoicing_zip',
        );
    }
}
