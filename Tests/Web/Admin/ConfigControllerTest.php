<?php


namespace Plugin\DataMigration43\Tests\Web\Admin;


use Eccube\Common\Constant;
use Eccube\Entity\Customer;
use Eccube\Entity\Order;
use Eccube\Entity\Product;
use Eccube\Tests\Web\Admin\AbstractAdminWebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

class ConfigControllerTest extends AbstractAdminWebTestCase
{
    public function setUp(): void
    {
        parent::setUp();
    }

    public function tearDown(): void
    {
        parent::tearDown();
    }

    public function versionProvider()
    {
        return [
            ['2_11_5', 1, 0, 3, 0],
            ['2_12_6', 1, 3, 2, 0],
            ['2_13_5', 1, 3, 2, 0],
            ['3_0_9', 1, 2, 6, 0],
            ['3_0_18', 1, 2, 4, 0],
            ['4_0_6', 1, 12, 20, 0],
            ['4_1_2', 1, 12, 20, 0],
            ['member_test', 0, 0, 0, 2], // Member import test
        ];
    }

    /**
     * @dataProvider versionProvider
     */
    public function testバックアップファイルをアップロードできるかテスト($v, $c, $p, $o, $m = 0)
    {
        $container = self::getContainer();
        $project_dir = $container->getParameter('kernel.project_dir');

        $file = $project_dir . '/app/Plugin/DataMigration43/Tests/Fixtures/' . $v . '.tar.gz';
        $testFile = $project_dir . '/app/Plugin/DataMigration43/Tests/Fixtures/test.tar.gz';

        $fs = new Filesystem();
        $fs->copy($file, $testFile);

        $file = new UploadedFile($testFile, 'test.tar.gz', 'application/x-tar', null, true);

        $post =
            [
                'config' => [
                    Constant::TOKEN_NAME => 'dummy',
                    'import_file' => $file,
                    'auth_magic' => 'dummy',
                ]
            ];

        // 2.11系のmysqlにはcreate tableが使われているので、商品を除外してテストする
        if ($v == '2_11_5') {
            $post['config']['customer_order_only'] = 1;
        }

        try {
            $this->client->request(
                'POST',
                $this->generateUrl('data_migration43_admin_config'),
                $post,
                ['config' => ['import_file' => $file]]
            );

            $customers = $this->entityManager->getRepository(Customer::class)->findAll();
            self::assertEquals($c, count($customers));

            if ($p > 0) {
                $products = $this->entityManager->getRepository(Product::class)->findAll();
                self::assertEquals($p, count($products));
            }

            $orders = $this->entityManager->getRepository(Order::class)->findAll();
            self::assertEquals($o, count($orders));

            if ($m > 0) {
                $members = $this->entityManager->getRepository(\Eccube\Entity\Member::class)->findAll();
                self::assertGreaterThanOrEqual($m, count($members), 'メンバーが正しくインポートされること');
                // 移行データ固有の値を検証
                $conn = $this->entityManager->getConnection();
                $testAdmin = $conn->fetchAssociative(
                    'SELECT * FROM dtb_member WHERE id = ?', [99]
                );
                self::assertNotFalse($testAdmin, 'メンバーid=99が存在すること');
                self::assertEquals('testadmin', $testAdmin['login_id']);
            }

            // ECCUBE_AUTH_MAGICの値を取得してアサート
            //$eccubeConfig = $container->get('Eccube\Common\EccubeConfig');
            //$authMagic = $eccubeConfig->get('eccube_auth_magic');
            //self::assertEquals('dummy', $authMagic);
        } catch (\Exception $e) {
            // エラーが発生した場合は、トランザクションをリセットしてから例外を再スローする
            if ($this->entityManager->getConnection()->isTransactionActive()) {
                $this->entityManager->getConnection()->rollBack();
                $this->entityManager->getConnection()->beginTransaction();
            }
            throw $e;
        }
    }

    /**
     * ECCUBE2Downloadsプラグインがインストール済みの場合、
     * ダウンロード商品のsale_type_idが222に書き換わることをテスト
     */
    public function testECCUBE2Downloadsダウンロード商品のsale_type_idが222になる()
    {
        $container = self::getContainer();
        $project_dir = $container->getParameter('kernel.project_dir');
        $conn = $this->entityManager->getConnection();

        $file = $project_dir . '/app/Plugin/DataMigration43/Tests/Fixtures/2_13_5.tar.gz';
        $testFile = $project_dir . '/app/Plugin/DataMigration43/Tests/Fixtures/test.tar.gz';

        $fs = new Filesystem();
        $fs->copy($file, $testFile);

        $file = new UploadedFile($testFile, 'test.tar.gz', 'application/x-tar', null, true);

        $post = [
            'config' => [
                Constant::TOKEN_NAME => 'dummy',
                'import_file' => $file,
                'auth_magic' => 'dummy',
            ]
        ];

        try {
            $this->client->request(
                'POST',
                $this->generateUrl('data_migration43_admin_config'),
                $post,
                ['config' => ['import_file' => $file]]
            );

            // ダウンロード商品(product_id=3)のsale_type_idが222であること
            $saleTypeId = $conn->fetchOne(
                "SELECT sale_type_id FROM dtb_product_class WHERE product_id = ? AND visible = true",
                [3]
            );
            self::assertEquals(222, (int)$saleTypeId, 'ダウンロード商品のsale_type_idが222であること');

            // 通常商品(product_id=1)のsale_type_idが222でないこと
            $normalSaleTypeId = $conn->fetchOne(
                "SELECT sale_type_id FROM dtb_product_class WHERE product_id = ? AND visible = true LIMIT 1",
                [1]
            );
            self::assertNotEquals(222, (int)$normalSaleTypeId, '通常商品のsale_type_idは222でないこと');

            // ダウンロード配送(product_type_id=2)のdeliveryのsale_type_idが222であること
            $delivSaleTypeId = $conn->fetchOne(
                "SELECT sale_type_id FROM dtb_delivery WHERE id = ?",
                [2]
            );
            self::assertEquals(222, (int)$delivSaleTypeId, 'ダウンロード配送のsale_type_idが222であること');

            // down_filename, down_realfilenameが移行されていること
            $downFilename = $conn->fetchOne(
                "SELECT down_filename FROM dtb_product_class WHERE product_id = ? AND visible = true",
                [3]
            );
            self::assertEquals('おなべレシピ.pdf', $downFilename, 'down_filenameが移行されていること');

            $downRealfilename = $conn->fetchOne(
                "SELECT down_realfilename FROM dtb_product_class WHERE product_id = ? AND visible = true",
                [3]
            );
            self::assertEquals('recipe_onabe.pdf', $downRealfilename, 'down_realfilenameが移行されていること');
        } catch (\Exception $e) {
            if ($this->entityManager->getConnection()->isTransactionActive()) {
                $this->entityManager->getConnection()->rollBack();
                $this->entityManager->getConnection()->beginTransaction();
            }
            throw $e;
        }
    }
    /**
     * 2.x の標準機能(メーカー・レビュー・おすすめ・関連商品・メルマガのテンプレート)が、
     * 入っている公式プラグイン(Maker42・ProductReview42・Recommend42・RelatedProduct42・MailMagazine42)へ移ること
     */
    public function test2系の標準機能のデータを公式プラグインへ移す()
    {
        $container = self::getContainer();
        $project_dir = $container->getParameter('kernel.project_dir');
        $conn = $this->entityManager->getConnection();

        $file = $project_dir . '/app/Plugin/DataMigration43/Tests/Fixtures/2_13_5_plugins.tar.gz';
        $testFile = $project_dir . '/app/Plugin/DataMigration43/Tests/Fixtures/test.tar.gz';

        $fs = new Filesystem();
        $fs->copy($file, $testFile);

        $file = new UploadedFile($testFile, 'test.tar.gz', 'application/x-tar', null, true);

        $post = [
            'config' => [
                Constant::TOKEN_NAME => 'dummy',
                'import_file' => $file,
                'auth_magic' => 'dummy',
            ]
        ];

        try {
            $this->client->request(
                'POST',
                $this->generateUrl('data_migration43_admin_config'),
                $post,
                ['config' => ['import_file' => $file]]
            );

            $sm = $conn->getSchemaManager();
            $checked = 0;

            if ($sm->tablesExist(['plg_maker'])) {
                $checked++;
                $makers = $conn->fetchAllAssociative('SELECT id, name FROM plg_maker ORDER BY id');
                self::assertSame([['id' => 1, 'name' => 'うみうし製菓']], array_map(function ($r) {
                    return ['id' => (int) $r['id'], 'name' => $r['name']];
                }, $makers), '消したメーカーは移さない');
                self::assertEquals(1, (int) $conn->fetchOne('SELECT maker_id FROM dtb_product WHERE id = 1'));
                self::assertEquals('https://maker.example.com', $conn->fetchOne('SELECT maker_url FROM dtb_product WHERE id = 1'));
                self::assertNull($conn->fetchOne('SELECT maker_id FROM dtb_product WHERE id = 2'));
            }

            if ($sm->tablesExist(['plg_product_review'])) {
                $checked++;
                $reviews = $conn->fetchAllAssociative('SELECT id, product_id, customer_id, status_id, recommend_level, title FROM plg_product_review ORDER BY id');
                self::assertCount(2, $reviews, '消したレビューは移さない');
                self::assertSame([1, 1, 1, 1, 5, 'おいしい'], [
                    (int) $reviews[0]['id'], (int) $reviews[0]['product_id'], (int) $reviews[0]['customer_id'],
                    (int) $reviews[0]['status_id'], (int) $reviews[0]['recommend_level'], $reviews[0]['title'],
                ]);
                self::assertNull($reviews[1]['customer_id']);
                self::assertEquals(2, (int) $reviews[1]['status_id'], '2.x の非表示は非公開に');
            }

            if ($sm->tablesExist(['plg_recommend_product'])) {
                $checked++;
                $recommends = $conn->fetchAllAssociative('SELECT product_id, comment FROM plg_recommend_product ORDER BY sort_no DESC');
                self::assertCount(2, $recommends);
                self::assertEquals(2, (int) $recommends[0]['product_id'], '2.x の rank 1 が先頭に出る');
                self::assertEquals('たまには鍋でもどうでしょう。', $recommends[0]['comment']);
            }

            if ($sm->tablesExist(['plg_related_product'])) {
                $checked++;
                $related = $conn->fetchAllAssociative('SELECT product_id, child_product_id, content FROM plg_related_product');
                self::assertCount(1, $related);
                self::assertEquals(2, (int) $related[0]['product_id']);
                self::assertEquals(1, (int) $related[0]['child_product_id']);
                self::assertEquals('お口直しに。', $related[0]['content']);
            }

            if ($sm->tablesExist(['plg_mailmaga_template'])) {
                $checked++;
                $templates = $conn->fetchAllAssociative('SELECT template_id, subject, body, html_body FROM plg_mailmaga_template ORDER BY template_id');
                self::assertCount(2, $templates);
                self::assertEquals('<p>こんにちは</p>', $templates[0]['html_body'], 'HTML のテンプレートは html_body に');
                self::assertEquals('こんにちは', $templates[0]['body']);
                self::assertNull($templates[1]['html_body']);
            }

            // 商品・会員・受注はいつもどおり移ること
            self::assertCount(3, $this->entityManager->getRepository(Product::class)->findAll());

            if ($checked === 0) {
                $this->markTestIncomplete('公式プラグインが入っていない環境なので、移した中身は確かめていない');
            }
        } catch (\Exception $e) {
            if ($this->entityManager->getConnection()->isTransactionActive()) {
                $this->entityManager->getConnection()->rollBack();
                $this->entityManager->getConnection()->beginTransaction();
            }
            throw $e;
        }
    }
    public function test設定画面に商品画像のファイルの案内が出る()
    {
        $crawler = $this->client->request('GET', $this->generateUrl('data_migration43_admin_config'));
        self::assertTrue($this->client->getResponse()->isSuccessful());
        self::assertStringContainsString('商品画像のファイル', $crawler->text());
        self::assertStringContainsString('html/upload/save_image/', $crawler->text());
    }

    public function test画像を取ってくるときURLがhttpでなければ400を返す()
    {
        $this->client->request('POST', $this->generateUrl('data_migration43_admin_fetch_images'), [
            Constant::TOKEN_NAME => 'dummy',
            'old_url' => 'file:///etc/',
        ]);
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        $data = json_decode($this->client->getResponse()->getContent(), true);
        self::assertStringContainsString('http', $data['error']);
    }
}
