<?php

namespace Plugin\DataMigration43\Tests\Service;

use Doctrine\DBAL\Connection;
use Eccube\Common\EccubeConfig;
use Eccube\Tests\EccubeTestCase;
use Plugin\DataMigration43\Service\ProductImageFetcher;
use Symfony\Component\Filesystem\Filesystem;

class ProductImageFetcherTest extends EccubeTestCase
{
    /** @var string */
    private $dir;

    /** @var ProductImageFetcher */
    private $fetcher;

    /** @var string[] */
    private $requested = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/dm43_images_' . uniqid();
        mkdir($this->dir, 0777, true);
        $dir = $this->dir;
        $this->fetcher = new class(self::getContainer()->get(EccubeConfig::class), $dir) extends ProductImageFetcher {
            private $testDir;

            public function __construct(EccubeConfig $config, string $dir)
            {
                parent::__construct($config);
                $this->testDir = $dir;
            }

            public function getSaveImageDir(): string
            {
                return $this->testDir;
            }
        };
    }

    public function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    private function png(): string
    {
        // 1x1 の透明な PNG
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    }

    private function connection(array $names): Connection
    {
        $em = $this->createMock(Connection::class);
        $em->method('fetchFirstColumn')->willReturn($names);

        return $em;
    }

    public function test名前の形を確かめる()
    {
        self::assertTrue(ProductImageFetcher::isSafeFileName('09011234_5678.jpg'));
        self::assertTrue(ProductImageFetcher::isSafeFileName('a-b.PNG'));
        self::assertFalse(ProductImageFetcher::isSafeFileName('../config.php'));
        self::assertFalse(ProductImageFetcher::isSafeFileName('a..jpg'));
        self::assertFalse(ProductImageFetcher::isSafeFileName('.htaccess'));
        self::assertFalse(ProductImageFetcher::isSafeFileName('dir/a.jpg'));
        self::assertFalse(ProductImageFetcher::isSafeFileName('a.php'));
        self::assertFalse(ProductImageFetcher::isSafeFileName('a.jpg.php'));
    }

    public function test旧サイトのURLを整える()
    {
        self::assertSame('https://old.example.com/upload/save_image/', ProductImageFetcher::normalizeBaseUrl(' https://old.example.com/upload/save_image '));
        self::assertSame('http://old.example.com/', ProductImageFetcher::normalizeBaseUrl('http://old.example.com'));
        self::assertNull(ProductImageFetcher::normalizeBaseUrl('ftp://old.example.com/'));
        self::assertNull(ProductImageFetcher::normalizeBaseUrl('file:///etc/'));
        self::assertNull(ProductImageFetcher::normalizeBaseUrl('old.example.com/upload'));
        self::assertNull(ProductImageFetcher::normalizeBaseUrl('https://old.example.com/?a=1'));
    }

    public function test足りない画像だけを取ってきて置く()
    {
        file_put_contents($this->dir . '/already.jpg', 'keep');
        $png = $this->png();
        $this->fetcher->setDownloader(function ($url) use ($png) {
            $this->requested[] = $url;
            if (strpos($url, 'missing.png') !== false) {
                return null;
            }
            if (strpos($url, 'notimage.jpg') !== false) {
                return '<html>404</html>';
            }

            return $png;
        });

        $em = $this->connection(['already.jpg', 'new.png', 'missing.png', 'notimage.jpg', '../evil.jpg', 'evil.php']);
        $result = $this->fetcher->fetchMissing($em, 'https://old.example.com/upload/save_image');

        self::assertSame(1, $result['fetched']);
        self::assertSame(['missing.png', 'notimage.jpg'], $result['failed']);
        self::assertSame(0, $result['remaining']);
        self::assertSame($png, file_get_contents($this->dir . '/new.png'));
        self::assertSame('keep', file_get_contents($this->dir . '/already.jpg'));
        self::assertFileDoesNotExist($this->dir . '/notimage.jpg');
        self::assertSame([
            'https://old.example.com/upload/save_image/new.png',
            'https://old.example.com/upload/save_image/missing.png',
            'https://old.example.com/upload/save_image/notimage.jpg',
        ], $this->requested);
        // 一時ファイルが残っていない
        self::assertSame(['already.jpg', 'new.png'], array_values(array_diff(scandir($this->dir), ['.', '..'])));
    }

    public function test一度に取る数を区切り取れなかったものは飛ばす()
    {
        $png = $this->png();
        $this->fetcher->setDownloader(function ($url) use ($png) {
            return strpos($url, 'a.jpg') !== false ? null : $png;
        });
        $em = $this->connection(['a.jpg', 'b.jpg', 'c.jpg']);

        $first = $this->fetcher->fetchMissing($em, 'https://old.example.com/', 2);
        self::assertSame(['fetched' => 1, 'failed' => ['a.jpg'], 'remaining' => 1], $first);

        $second = $this->fetcher->fetchMissing($em, 'https://old.example.com/', 2, $first['failed']);
        self::assertSame(['fetched' => 1, 'failed' => [], 'remaining' => 0], $second);
        self::assertFileExists($this->dir . '/c.jpg');
    }

    public function testURLがhttpでなければ止める()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->fetcher->fetchMissing($this->connection([]), 'file:///etc/');
    }
}
