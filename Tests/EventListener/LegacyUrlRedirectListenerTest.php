<?php

namespace Plugin\DataMigration43\Tests\EventListener;

use Eccube\Tests\Web\AbstractWebTestCase;

class LegacyUrlRedirectListenerTest extends AbstractWebTestCase
{
    public function redirectProvider()
    {
        return [
            ['/products/detail.php?product_id=1', '/products/detail/1'],
            ['/html/products/detail.php?product_id=2', '/products/detail/2'],
            ['/products/list.php?category_id=3', '/products/list?category_id=3'],
            ['/products/list.php', '/products/list'],
            ['/cart/index.php', '/cart'],
            ['/mypage/login.php', '/mypage/login'],
            ['/entry/kiyaku.php', '/help/agreement'],
            ['/abouts/index.php', '/help/about'],
            ['/order/index.php', '/help/tradelaw'],
            ['/guide/privacy.php', '/help/privacy'],
            ['/contact/index.php', '/contact'],
        ];
    }

    /**
     * @dataProvider redirectProvider
     */
    public function test旧URLを新しいURLへ301で転送する($from, $to)
    {
        $this->client->request('GET', $from);
        $response = $this->client->getResponse();

        $this->assertSame(301, $response->getStatusCode(), $from);
        $location = $response->headers->get('Location');
        $this->assertStringEndsWith($to, $location, $from);
    }

    public function test商品IDが数字でなければ転送しない()
    {
        $this->client->request('GET', '/products/detail.php?product_id=abc');
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function test知らないURLは404のまま()
    {
        $this->client->request('GET', '/no-such-page.php');
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testPOSTは転送しない()
    {
        $this->client->request('POST', '/products/detail.php?product_id=1');
        $this->assertNotSame(301, $this->client->getResponse()->getStatusCode());
    }
}
