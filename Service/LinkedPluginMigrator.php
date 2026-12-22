<?php

namespace Plugin\DataMigration43\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * 「つながるプラグイン」へ、前のお店のデータを渡す。
 *
 * | 前のお店                                   | 渡す先(プラグイン)                          |
 * |-------------------------------------------|--------------------------------------------|
 * | 2.x の dtb_review、4.0/4.1 の plg_product_review | レビュー (Review42)                   |
 * | 2.x の定休日、4.1 の定休日カレンダー(今日から先)    | お届け日カレンダー (DeliveryCalendar42) |
 * | 移した注文                                  | 置くだけレコメンド (RecommendBlock) の数え直し  |
 *
 * 相手が有効でないときは何もしない。ここで失敗しても、商品・会員・受注の移行は済んでいるので止めない。
 */
class LinkedPluginMigrator extends AbstractPluginMigrator
{
    /** @var EntityManagerInterface */
    private $entityManager;

    public function __construct(DataMigrationService $dataMigrationService, EntityManagerInterface $entityManager)
    {
        parent::__construct($dataMigrationService);
        $this->entityManager = $entityManager;
    }

    /**
     * 商品・会員・受注を移し終えてから動かす。
     */
    public function migrate(Connection $em, string $csvDir): void
    {
        $this->run($em, 'Review42', function () use ($em, $csvDir) {
            $this->migrateReview($em, $csvDir);
        });
        $this->run($em, 'DeliveryCalendar42', function () use ($csvDir) {
            $this->migrateCalendar($csvDir);
        });
        $this->rebuildRecommend($em);
    }

    /**
     * 「一緒に買われている商品」を全注文から数え直す。
     * 移行は SQL で直接書くので、注文が入ったときの数え足しが働かない。
     */
    public function rebuildRecommend(Connection $em): void
    {
        $this->run($em, 'RecommendBlock', function () {
            $indexer = 'Plugin\\RecommendBlock\\Service\\Indexer';
            if (!class_exists($indexer)) {
                return;
            }
            (new $indexer($this->entityManager))->rebuildBought();
            $this->messages[] = '移した注文から「一緒に買われている商品」を数え直しました(置くだけレコメンド)。';
        });
    }

    private function run(Connection $em, string $code, callable $step): void
    {
        if (!$em->fetchOne('SELECT COUNT(*) FROM dtb_plugin WHERE code = ? AND enabled = ?', [$code, true], [\PDO::PARAM_STR, \PDO::PARAM_BOOL])) {
            return;
        }
        try {
            $step();
        } catch (\Throwable $e) {
            log_error('[DataMigration43] つながるプラグインへの引き継ぎに失敗しました', ['code' => $code, 'message' => $e->getMessage()]);
        }
    }

    /**
     * 公開しているレビューだけを移す(Review42 は、理由の無い非公開を持てない)。
     * もう一度移したときに重ならないよう、前に取り込んだ分だけを入れ直す。
     */
    private function migrateReview(Connection $em, string $csvDir): void
    {
        $isVersion4 = $this->dataMigrationService->isVersion('4.0/4.1');
        $rows = $this->readCsv($csvDir . ($isVersion4 ? 'plg_product_review.csv' : 'dtb_review.csv'));
        $rows = array_filter($rows, function ($r) {
            return empty($r['del_flg']) && (int) ($r['status_id'] ?? $r['status'] ?? 0) === 1;
        });
        if (!$rows) {
            return;
        }

        $reviewClass = 'Plugin\\Review42\\Entity\\Review';
        if (!class_exists($reviewClass)) {
            return;
        }
        // 前に取り込んだレビューの付いていた商品も、星を数え直す
        $reviewed = array_fill_keys(array_column($this->entityManager->createQuery(
            'SELECT DISTINCT IDENTITY(r.Product) AS id FROM ' . $reviewClass . ' r WHERE r.source = :source'
        )->execute(['source' => $reviewClass::SOURCE_IMPORT]), 'id'), true);
        $this->entityManager->createQuery('DELETE FROM ' . $reviewClass . ' r WHERE r.source = :source')
            ->execute(['source' => $reviewClass::SOURCE_IMPORT]);

        $productIds = $this->ids($em, 'dtb_product');
        $customerIds = $this->ids($em, 'dtb_customer');
        // 2.x の日時はお店の時刻、4 系は UTC で入っている
        $timezone = new \DateTimeZone($isVersion4 ? 'UTC' : date_default_timezone_get());
        $count = 0;
        foreach ($rows as $r) {
            $productId = (int) $r['product_id'];
            if (!isset($productIds[$productId])) {
                continue;
            }
            $customerId = (int) ($r['customer_id'] ?? 0);
            $Review = new $reviewClass();
            $Review->setProduct($this->entityManager->getReference('Eccube\\Entity\\Product', $productId))
                ->setCustomer(isset($customerIds[$customerId]) ? $this->entityManager->getReference('Eccube\\Entity\\Customer', $customerId) : null)
                ->setRating(max(1, min(5, (int) ($r['recommend_level'] ?? 0))))
                ->setNickname(mb_substr((string) $r['reviewer_name'], 0, 50))
                ->setBody(trim(trim((string) $r['title']) . "\n" . trim((string) $r['comment'])))
                ->setSource($reviewClass::SOURCE_IMPORT)
                ->setCreateDate(new \DateTime($this->date($r['create_date'] ?? null), $timezone));
            $this->entityManager->persist($Review);
            $reviewed[$productId] = true;
            $count++;
        }

        // 公式の商品レビューからの取り込みを後で押しても、同じものが 2 つにならないように
        $Config = $this->entityManager->getRepository('Plugin\\Review42\\Entity\\Config')->get();
        $Config->setImported(true);
        $this->entityManager->persist($Config);
        $this->entityManager->flush();

        $Stats = $this->entityManager->getRepository('Plugin\\Review42\\Entity\\ProductStat');
        foreach (array_keys($reviewed) as $productId) {
            if (isset($productIds[$productId])) {
                $Stats->recalc($productId);
            }
        }
        if ($count > 0) {
            $this->messages[] = sprintf('前のお店のレビューを %d 件引き継ぎました(レビュー)。', $count);
        }
    }

    private function migrateCalendar(string $csvDir): void
    {
        $dayClass = 'Plugin\\DeliveryCalendar42\\Entity\\Day';
        if (!class_exists($dayClass)) {
            return;
        }
        $changed = false;

        // 2.x の定休日(曜日。0 = 日 … 6 = 土 を | でつないである)
        $baseinfo = $this->readCsv($csvDir . 'dtb_baseinfo.csv');
        preg_match_all('/[0-6]/', (string) ($baseinfo[0]['regular_holiday_ids'] ?? ''), $matches);
        if ($matches[0]) {
            $Config = $this->entityManager->getRepository('Plugin\\DeliveryCalendar42\\Entity\\Config')->get();
            $Config->setClosedWeekdays(array_map('intval', array_unique($matches[0])));
            $this->entityManager->persist($Config);
            $changed = true;
        }

        // 4.1 の定休日カレンダー(日付。UTC で入っている)。過ぎた日は要らない
        $today = date('Y-m-d');
        $days = [];
        foreach ($this->readCsv($csvDir . 'dtb_calendar.csv') as $r) {
            if (empty($r['holiday'])) {
                continue;
            }
            $day = (new \DateTime($this->date($r['holiday']), new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
            if ($day >= $today) {
                $days[$day] = true;
            }
        }
        foreach (array_keys($days) as $day) {
            $Day = $this->entityManager->getRepository($dayClass)->findOneBy(['day' => $day]) ?: new $dayClass($day);
            $Day->setClosed(true);
            $this->entityManager->persist($Day);
            $changed = true;
        }

        if ($changed) {
            $this->entityManager->flush();
            $this->messages[] = '前のお店の定休日を引き継ぎました(お届け日カレンダー)。';
        }
    }
}
