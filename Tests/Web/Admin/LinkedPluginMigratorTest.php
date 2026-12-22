<?php

namespace Plugin\DataMigration43\Tests\Web\Admin;

use Eccube\Common\Constant;
use Eccube\Entity\Order;
use Eccube\Tests\Web\Admin\AbstractAdminWebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * 「つながるプラグイン」へ、前のお店のデータが渡ること。
 * 相手のプラグイン(Review42・DeliveryCalendar42・RecommendBlock・ShippingLabel42・Receipt42・GuestMypage42)が
 * 有効でない環境では飛ばす。
 */
class LinkedPluginMigratorTest extends AbstractAdminWebTestCase
{
    /** @var string */
    private $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/dm43-' . uniqid();
        mkdir($this->workDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->workDir);
        parent::tearDown();
    }

    public function test2系のレビューと定休日を引き継ぐ()
    {
        $this->needs('Review42', 'DeliveryCalendar42');
        $edit = ['dtb_baseinfo.csv' => function (array $r) {
            $r['regular_holiday_ids'] = '0|3';

            return $r;
        }];
        $this->migrate('2_13_5_plugins', $edit);
        // もう一度移しても、レビューは 2 つにならない
        $this->migrate('2_13_5_plugins', $edit);

        $conn = $this->entityManager->getConnection();
        $reviews = $conn->fetchAllAssociative('SELECT product_id, customer_id, rating, nickname, body, source FROM plg_review42_review');
        self::assertCount(1, $reviews, '消したもの・非表示のものは引き継がない');
        self::assertSame([1, 1, 5, '山田', "おいしい\nまた買います", 'import'], [
            (int) $reviews[0]['product_id'], (int) $reviews[0]['customer_id'], (int) $reviews[0]['rating'],
            $reviews[0]['nickname'], $reviews[0]['body'], $reviews[0]['source'],
        ]);
        self::assertSame(1, (int) $conn->fetchOne('SELECT review_count FROM plg_review42_product_stat WHERE product_id = 1'));
        self::assertSame('0,3', $conn->fetchOne('SELECT closed_weekdays FROM plg_delivery_calendar42_config'));
    }

    public function test4系のレビューと定休日カレンダーを引き継ぐ()
    {
        $this->needs('Review42', 'DeliveryCalendar42');
        $future = new \DateTime('+10 days midnight');
        $utc = (clone $future)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->migrate('4_1_2', [], [
            'plg_product_review.csv' => ['1,,1,1,1,海,,いい,また買う,4,"2022-08-01 00:00:00","2022-08-01 00:00:00"', '2,,1,,2,山,,だめ,隠したもの,1,"2022-08-01 00:00:00","2022-08-01 00:00:00"'],
            'dtb_calendar.csv' => ['1,棚卸し,"' . $utc . '","2022-08-01 00:00:00","2022-08-01 00:00:00",calendar', '2,昔の休み,"2022-08-10 15:00:00","2022-08-01 00:00:00","2022-08-01 00:00:00",calendar'],
        ]);

        $conn = $this->entityManager->getConnection();
        self::assertSame(['4'], array_map('strval', $conn->fetchFirstColumn('SELECT rating FROM plg_review42_review')));
        self::assertSame([$future->format('Y-m-d')], $conn->fetchFirstColumn('SELECT day FROM plg_delivery_calendar42_day'));
    }

    public function test移した注文が送り状と領収書とゲストのマイページとレコメンドで使える()
    {
        $this->needs('ShippingLabel42', 'Receipt42', 'GuestMypage42', 'RecommendBlock');
        $this->migrate('2_13_5_plugins', ['dtb_order.csv' => function (array $r) {
            // 注文 1(会員)は発送済み、注文 2(会員でない人)は未発送のまま
            if ($r['order_id'] === '1') {
                $r['status'] = '5';
                $r['commit_date'] = '2021-03-01 10:00:00';
            }

            return $r;
        }]);
        $em = $this->entityManager;
        $em->clear();

        $plannerClass = 'Plugin\\ShippingLabel42\\Service\\ShipPlanner';
        self::assertTrue(class_exists($plannerClass));
        $planner = new $plannerClass($em, $em->getRepository(\Eccube\Entity\Plugin::class));
        self::assertSame([2], array_map(function ($Shipping) {
            return $Shipping->getOrder()->getId();
        }, $planner->pending()));

        $receiptStatuses = $em->getRepository('Plugin\\Receipt42\\Entity\\Config')->get()->getOrderStatusIds();
        self::assertContains($em->find(Order::class, 1)->getOrderStatus()->getId(), $receiptStatuses);

        $Guest = $em->find(Order::class, 2);
        self::assertNull($Guest->getCustomer());
        self::assertNotNull($Guest->getOrderDate());
        self::assertSame('aaa@example.com', $Guest->getEmail());
        self::assertNotEmpty($Guest->getOrderNo());

        self::assertGreaterThan(0, (int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM plg_recommend_block_pair WHERE kind = 'b'"));
    }

    private function needs(string ...$codes): void
    {
        foreach ($codes as $code) {
            if (!$this->entityManager->getRepository(\Eccube\Entity\Plugin::class)->findOneBy(['code' => $code, 'enabled' => true])) {
                self::markTestSkipped($code . ' が入っていない環境なので飛ばす');
            }
        }
    }

    /**
     * 見本のバックアップの CSV を書き換えてから、画面と同じようにアップロードする。
     *
     * @param array<string, callable> $edits  ファイル名 => 1 行を受け取って返す
     * @param array<string, string[]> $append ファイル名 => 足す行
     */
    private function migrate(string $fixture, array $edits = [], array $append = []): void
    {
        $dir = $this->workDir . '/' . uniqid('b');
        mkdir($dir);
        $source = $this->workDir . '/' . $fixture . '.tar.gz';
        copy(__DIR__ . '/../../Fixtures/' . $fixture . '.tar.gz', $source);
        self::assertTrue((new \Archive_Tar($source))->extract($dir));

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $name = $file->getFilename();
            if (isset($edits[$name])) {
                $in = fopen($file->getPathname(), 'r');
                $head = fgetcsv($in);
                $rows = [$head];
                while (($row = fgetcsv($in)) !== false) {
                    $rows[] = array_values($edits[$name](array_combine($head, $row)));
                }
                fclose($in);
                $out = fopen($file->getPathname(), 'w');
                foreach ($rows as $row) {
                    fputcsv($out, $row);
                }
                fclose($out);
            }
            if (isset($append[$name])) {
                file_put_contents($file->getPathname(), rtrim(file_get_contents($file->getPathname())) . "\n" . implode("\n", $append[$name]) . "\n");
            }
        }

        clearstatcache(); // 書き換える前の大きさで固めないように
        $archive = $this->workDir . '/' . uniqid('up') . '.tar.gz';
        $tar = new \Archive_Tar($archive, 'gz');
        $tar->createModify(glob($dir . '/*.csv'), '', $dir);
        $upload = new UploadedFile($archive, 'test.tar.gz', 'application/x-tar', null, true);
        // 移行でメンバーが入れ替わるので、毎回ログインし直す
        $this->loginTo($this->createMember('dm43-' . uniqid()));
        $this->client->catchExceptions(false);
        $this->client->request('POST', $this->generateUrl('data_migration43_admin_config'), [
            'config' => [Constant::TOKEN_NAME => 'dummy', 'import_file' => $upload, 'auth_magic' => 'dummy'],
        ], ['config' => ['import_file' => $upload]]);
        self::assertTrue($this->client->getResponse()->isRedirect());
    }
}
