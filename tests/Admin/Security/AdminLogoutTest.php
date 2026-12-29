<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Admin\Security;

use CeskaKruta\Web\Tests\Support\AdminWebTestCase;

final class AdminLogoutTest extends AdminWebTestCase
{
    public function testLogout(): void
    {
        $this->loginAsAdmin();
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        // An opened address only shows the button
        $this->client->request('GET', '/admin/logout');
        $this->assertRedirectsTo('/admin');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->selectButton('Odhlásit')->form());

        $this->assertRedirectsTo('/admin/login');

        $this->client->request('GET', '/admin');
        $this->assertRedirectsTo('/admin/login');
    }
}
