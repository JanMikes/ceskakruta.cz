<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Cart;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CartItemsTest extends ShopWebTestCase
{
    public function testAddsItemsThroughTheProductForm(): void
    {
        $crawler = $this->client->request('GET', '/nase-nabidka');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Krůtí prsa', $crawler->filter('section')->text());
        self::assertStringNotContainsString('Krůtí paštika', $crawler->filter('section')->text(), 'Inactive product is not offered.');

        $form = $crawler->filter(sprintf('form[action="/nase-nabidka?productId=%d"]', self::MEAT))->form();
        $this->client->submit($form, ['add_to_cart_form[quantity]' => '2', 'add_to_cart_form[slice]' => true]);

        $this->assertRedirectsTo('/nase-nabidka');
        $this->client->followRedirect();
        $this->assertFlash('success', 'Přidáno do košíku');

        self::assertSame([$this->line('Krůtí prsa', '2', slice: true)], $this->cartLines());
        self::assertSame(578, $this->cartTotal());
    }

    #[DataProvider('decimalQuantities')]
    public function testQuantityAcceptsDecimalPointAndComma(string $quantity, string $expected, int $total): void
    {
        $this->addToCart(self::MEAT, $quantity);

        self::assertSame([$this->line('Krůtí prsa', $expected)], $this->cartLines());
        self::assertSame($total, $this->cartTotal());
    }

    /**
     * @return \Generator<string, array{string, string, int}>
     */
    public static function decimalQuantities(): \Generator
    {
        yield 'point' => ['1.5', '1.5', 434]; // 433.5
        yield 'comma' => ['1,5', '1.5', 434];
        yield 'quarter' => ['0.25', '0.25', 72]; // 72.25
    }

    public function testSameProductIsMergedOnlyWithTheSameSliceAndPack(): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->addToCart(self::MEAT, '0.5');
        $this->addToCart(self::MEAT, '2', ['pack' => '1']);
        $this->addToCart(self::HAM, '3');

        self::assertSame([
            $this->line('Krůtí prsa', '1.5'),
            $this->line('Krůtí prsa', '2', pack: true),
            $this->line('Krůtí šunka', '3'),
        ], $this->cartLines());
        // 434 + (578 + 15 packing once per line) + 267
        self::assertSame(1294, $this->cartTotal());
    }

    public function testProductWithForcedPackingIsAlwaysPacked(): void
    {
        // Fixture product 3001: force_packing = 1, 199 Kč, packing 20 Kč
        $this->addToCart(3001, '1');

        self::assertSame([$this->line('Krůtí stehno test', '1', pack: true)], $this->cartLines());
        self::assertSame(219, $this->cartTotal());
    }

    public function testUnknownAndInactiveProductsAreNotAdded(): void
    {
        foreach ([102, 999999] as $productId) {
            $this->client->request('POST', '/nase-nabidka?productId=' . $productId, [
                'add_to_cart_form' => ['_token' => 'csrf-token', 'productId' => (string) $productId, 'quantity' => '1'],
            ]);
            self::assertResponseIsSuccessful();
        }

        self::assertSame([], $this->cartLines());
    }

    /**
     * SUSPECTED BUG: the form of /product/{id} always adds one piece of product 1 (hardcoded in ProductDetailController),
     * whatever product and quantity is submitted. Nothing links to the page.
     */
    public function testProductDetailAlwaysAddsProductOne(): void
    {
        $this->connection()->update('product', ['type' => 1], ['id' => 1]); // a turkey would need weights in the calendar

        $this->client->request('POST', '/product/' . self::MEAT, [
            'add_to_cart_form' => ['_token' => 'csrf-token', 'productId' => (string) self::MEAT, 'quantity' => '3'],
        ]);

        $this->assertRedirectsTo('/product/' . self::MEAT);
        self::assertSame([$this->line('Krůta celá s droby', '1')], $this->cartLines());
    }

    #[DataProvider('refusedQuantities')]
    public function testQuantityHasToBeAPositiveNumber(string $quantity): void
    {
        $this->addToCart(self::MEAT, '2');

        foreach (['/nase-nabidka', '/nase-nabidka/kruty-a-krocani', '/nase-nabidka/kruty-a-krocani/vahovy-kalendar'] as $page) {
            $this->client->request('POST', $page . '?productId=' . self::MEAT, [
                'add_to_cart_form' => ['_token' => 'csrf-token', 'productId' => (string) self::MEAT, 'quantity' => $quantity],
            ]);
            $this->assertRedirectsTo($page);
            $this->client->followRedirect();
            $this->assertFlash('danger', 'množství musí být číslo větší než nula');
        }

        self::assertSame([$this->line('Krůtí prsa', '2')], $this->cartLines());
    }

    #[DataProvider('refusedQuantities')]
    public function testChangedQuantityHasToBeAPositiveNumber(string $quantity): void
    {
        $this->addToCart(self::MEAT, '2');

        $this->changeItem(0, ['quantity' => $quantity, 'note' => 'Neuložená']);
        $this->client->followRedirect();

        $this->assertFlash('danger', 'Množství musí být číslo větší než nula');
        self::assertSame('', $this->flashes('success'));
        self::assertSame([$this->line('Krůtí prsa', '2')], $this->cartLines());
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function refusedQuantities(): \Generator
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'negative decimal' => ['-0,5'];
        yield 'empty' => [''];
        yield 'not a number' => ['dva'];
    }

    public function testChangesQuantityNoteSliceAndPack(): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->addToCart(self::HAM, '1');

        $this->changeItem(0, ['quantity' => '2.5', 'note' => 'Na tenké plátky', 'slice' => true, 'pack' => true]);
        $this->client->followRedirect();
        $this->assertFlash('success', 'Košík přepočítán');

        self::assertSame([
            $this->line('Krůtí prsa', '2.5', 'Na tenké plátky', slice: true, pack: true),
            $this->line('Krůtí šunka', '1'),
        ], $this->cartLines());
        // 722.5 → 723 + 15 packing + 89
        self::assertSame(827, $this->cartTotal());

        // Unchecked checkboxes and an empty note reset the options
        $this->changeItem(0, ['quantity' => '1', 'note' => '', 'slice' => false, 'pack' => false]);
        self::assertSame($this->line('Krůtí prsa', '1'), $this->cartLines()[0]);
    }

    public function testChangeUrlOpenedDirectlyGoesBackToTheCart(): void
    {
        $this->client->request('GET', '/prepocitat-kosik?cartItem=0');

        $this->assertRedirectsTo('/nakupni-kosik');
    }

    public function testRemovesItemByItsPosition(): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->addToCart(self::HAM, '1');
        $this->addToCart(3001, '1');

        $this->post('/odebrat-z-kosiku/1');
        $this->assertRedirectsTo('/nakupni-kosik');
        $this->client->followRedirect();
        $this->assertFlash('success', 'Odstraněno z košíku');
        self::assertSame(['Krůtí prsa', 'Krůtí stehno test'], array_column($this->cartLines(), 'title'));

        // Positions are renumbered
        $this->post('/odebrat-z-kosiku/1');
        self::assertSame(['Krůtí prsa'], array_column($this->cartLines(), 'title'));

        // Unknown position does nothing (and says it did)
        $this->post('/odebrat-z-kosiku/7');
        $this->assertRedirectsTo('/nakupni-kosik');
        self::assertSame(['Krůtí prsa'], array_column($this->cartLines(), 'title'));
    }

    public function testEmptyCartKeepsTheCoupon(): void
    {
        $this->insertCoupon('SLEVA10');
        $this->addToCart(self::MEAT, '1');
        $this->useCoupon('SLEVA10');
        self::assertSame(260, $this->cartTotal());

        $this->post('/vyprazdnit-kosik');

        $this->assertRedirectsTo('/nakupni-kosik');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Váš košík je prázdný.', self::text($crawler->filter('section.content-section')));

        $this->addToCart(self::MEAT, '1');
        self::assertSame(260, $this->cartTotal());
    }

    public function testDeactivatedProductDisappearsFromTheCart(): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->addToCart(self::HAM, '1');
        $this->connection()->update('product', ['active_flag' => 0], ['id' => self::HAM]);

        self::assertSame(289, $this->cartTotal());
        self::assertSame(['Krůtí prsa'], array_column($this->cartLines(), 'title'));
    }

    /**
     * Prices are not stored in the session.
     */
    public function testPriceChangeAppliesToItemsAlreadyInTheCart(): void
    {
        $this->addToCart(self::MEAT, '2');
        $this->connection()->update('product', ['price' => 300], ['id' => self::MEAT]);

        self::assertSame(600, $this->cartTotal());
    }

    /**
     * @param array<string, string|bool> $values
     */
    private function changeItem(int $position, array $values): void
    {
        $crawler = $this->client->request('GET', '/nakupni-kosik');
        $form = $crawler->filter(sprintf('form[action="/prepocitat-kosik?cartItem=%d"]', $position))->form();

        $fields = [];
        foreach ($values as $name => $value) {
            $fields['change_cart_item_form[' . $name . ']'] = $value;
        }

        $this->client->submit($form, $fields);
        $this->assertRedirectsTo('/nakupni-kosik');
    }

    /**
     * @return array{title: string, quantity: string, note: string, slice: bool, pack: bool}
     */
    private function line(string $title, string $quantity, string $note = '', bool $slice = false, bool $pack = false): array
    {
        return ['title' => $title, 'quantity' => $quantity, 'note' => $note, 'slice' => $slice, 'pack' => $pack];
    }
}
