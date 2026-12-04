<?php

namespace Plugin\DataMigration43\Service;

use Doctrine\DBAL\Connection;

/**
 * EC-CUBE 2.x の標準機能のデータを、EC-CUBE 4.2/4.3 の公式プラグインへ移す。
 *
 * | 2.x のテーブル          | 移す先(プラグイン)                         |
 * |------------------------|-------------------------------------------|
 * | dtb_maker              | plg_maker・dtb_product.maker_id (Maker42)   |
 * | dtb_products.comment1  | dtb_product.maker_url (Maker42)             |
 * | dtb_review             | plg_product_review (ProductReview42)        |
 * | dtb_best_products      | plg_recommend_product (Recommend42)         |
 * | dtb_recommend_products | plg_related_product (RelatedProduct42)      |
 * | dtb_mailmaga_template  | plg_mailmaga_template (MailMagazine42)      |
 *
 * 移す先のプラグインが入っていない(テーブルが無い)ときは、何もしない。
 * 4.0/4.1 からの移行では plg_* のテーブルがそのまま移るので、ここは使わない。
 */
class StandardPluginMigrator
{
    /** @var DataMigrationService */
    private $dataMigrationService;

    /** @var string[] 移した結果のメッセージ */
    private $messages = [];

    public function __construct(DataMigrationService $dataMigrationService)
    {
        $this->dataMigrationService = $dataMigrationService;
    }

    /**
     * @return string[]
     */
    public function getMessages(): array
    {
        return $this->messages;
    }

    /**
     * メーカー。dtb_product.maker_id が plg_maker を参照するので、商品より先に入れる。
     */
    public function migrateMakerBeforeProducts(Connection $em, string $csvDir): void
    {
        if (!$this->hasTable($em, 'plg_maker')) {
            return;
        }
        $rows = $this->readCsv($csvDir . 'dtb_maker.csv');
        $this->dataMigrationService->resetTable($em, 'plg_maker');

        // 2.x は rank の小さい順に出す。Maker42 は sort_no の大きい順に出す
        $rows = array_values(array_filter($rows, function ($r) {
            return empty($r['del_flg']);
        }));
        usort($rows, function ($a, $b) {
            return (int) ($a['rank'] ?? 0) <=> (int) ($b['rank'] ?? 0);
        });

        $count = count($rows);
        foreach ($rows as $i => $r) {
            $this->insertRow($em, 'plg_maker', [
                'id' => (int) $r['maker_id'],
                'name' => (string) $r['name'],
                'sort_no' => $count - $i,
                'create_date' => $this->date($r['create_date'] ?? null),
                'update_date' => $this->date($r['update_date'] ?? null),
                'discriminator_type' => 'maker',
            ]);
        }
        $this->setSeq($em, 'plg_maker', 'id');
        if ($count > 0) {
            $this->messages[] = sprintf('メーカーを %d 件移しました。', $count);
        }
    }

    /**
     * 商品・会員を移したあとに動かす。
     */
    public function migrateAfterProducts(Connection $em, string $csvDir): void
    {
        $productIds = $this->ids($em, 'dtb_product');
        $customerIds = $this->ids($em, 'dtb_customer');

        $this->fixProductMaker($em, $csvDir);
        $this->migrateReview($em, $csvDir, $productIds, $customerIds);
        $this->migrateRecommend($em, $csvDir, $productIds);
        $this->migrateRelated($em, $csvDir, $productIds);
        $this->migrateMailmagaTemplate($em, $csvDir);
    }

    /**
     * 商品のメーカーの URL(2.x の comment1)を移し、無いメーカーを指す maker_id を外す。
     */
    private function fixProductMaker(Connection $em, string $csvDir): void
    {
        if (!$this->hasColumn($em, 'dtb_product', 'maker_id')) {
            return;
        }
        $makerIds = $this->hasTable($em, 'plg_maker') ? $this->ids($em, 'plg_maker') : [];

        foreach ($this->readCsv($csvDir . 'dtb_products.csv') as $r) {
            $set = [];
            $makerId = (int) ($r['maker_id'] ?? 0);
            $set['maker_id'] = isset($makerIds[$makerId]) ? $makerId : null;
            if ($this->hasColumn($em, 'dtb_product', 'maker_url')) {
                $url = trim((string) ($r['comment1'] ?? ''));
                $set['maker_url'] = $url !== '' ? mb_substr($url, 0, 1024) : null;
            }
            $em->update('dtb_product', $set, ['id' => (int) $r['product_id']]);
        }
    }

    private function migrateReview(Connection $em, string $csvDir, array $productIds, array $customerIds): void
    {
        if (!$this->hasTable($em, 'plg_product_review')) {
            return;
        }
        $this->dataMigrationService->resetTable($em, 'plg_product_review');

        $sexIds = $this->ids($em, 'mtb_sex');
        $count = 0;
        foreach ($this->readCsv($csvDir . 'dtb_review.csv') as $r) {
            if (!empty($r['del_flg']) || !isset($productIds[(int) $r['product_id']])) {
                continue;
            }
            $customerId = (int) ($r['customer_id'] ?? 0);
            $sexId = (int) ($r['sex'] ?? 0);
            $level = max(1, min(5, (int) ($r['recommend_level'] ?? 0)));
            $this->insertRow($em, 'plg_product_review', [
                'id' => (int) $r['review_id'],
                'sex_id' => isset($sexIds[$sexId]) ? $sexId : null,
                'product_id' => (int) $r['product_id'],
                'customer_id' => isset($customerIds[$customerId]) ? $customerId : null,
                // 2.x も 4 系も 1 = 表示、2 = 非表示
                'status_id' => ((int) ($r['status'] ?? 2)) === 1 ? 1 : 2,
                'reviewer_name' => (string) $r['reviewer_name'],
                'reviewer_url' => ($r['reviewer_url'] ?? '') !== '' ? $r['reviewer_url'] : null,
                'title' => mb_substr((string) $r['title'], 0, 50),
                'comment' => (string) $r['comment'],
                'recommend_level' => $level,
                'create_date' => $this->date($r['create_date'] ?? null),
                'update_date' => $this->date($r['update_date'] ?? null),
                'discriminator_type' => 'productreview',
            ]);
            $count++;
        }
        $this->setSeq($em, 'plg_product_review', 'id');
        if ($count > 0) {
            $this->messages[] = sprintf('商品レビューを %d 件移しました。', $count);
        }
    }

    private function migrateRecommend(Connection $em, string $csvDir, array $productIds): void
    {
        if (!$this->hasTable($em, 'plg_recommend_product')) {
            return;
        }
        $this->dataMigrationService->resetTable($em, 'plg_recommend_product');

        $rows = array_values(array_filter($this->readCsv($csvDir . 'dtb_best_products.csv'), function ($r) use ($productIds) {
            return empty($r['del_flg']) && isset($productIds[(int) $r['product_id']]);
        }));
        // 2.x は rank の小さい順、Recommend42 は sort_no の大きい順に出す
        usort($rows, function ($a, $b) {
            return (int) $a['rank'] <=> (int) $b['rank'];
        });

        // Recommend42 は 1 商品 1 件
        $seen = [];
        $count = count($rows);
        foreach ($rows as $i => $r) {
            $productId = (int) $r['product_id'];
            if (isset($seen[$productId])) {
                continue;
            }
            $seen[$productId] = true;
            $this->insertRow($em, 'plg_recommend_product', [
                'recommend_id' => (int) $r['best_id'],
                'product_id' => $productId,
                'comment' => ($r['comment'] ?? '') !== '' ? $r['comment'] : null,
                'sort_no' => $count - $i,
                'visible' => 1,
                'create_date' => $this->date($r['create_date'] ?? null),
                'update_date' => $this->date($r['update_date'] ?? null),
                'discriminator_type' => 'recommendproduct',
            ]);
        }
        $this->setSeq($em, 'plg_recommend_product', 'recommend_id');
        if ($seen) {
            $this->messages[] = sprintf('おすすめ商品を %d 件移しました。', count($seen));
        }
    }

    private function migrateRelated(Connection $em, string $csvDir, array $productIds): void
    {
        if (!$this->hasTable($em, 'plg_related_product')) {
            return;
        }
        $this->dataMigrationService->resetTable($em, 'plg_related_product');

        $rows = array_values(array_filter($this->readCsv($csvDir . 'dtb_recommend_products.csv'), function ($r) use ($productIds) {
            return isset($productIds[(int) $r['product_id']]) && isset($productIds[(int) $r['recommend_product_id']]);
        }));
        // 2.x の並び(商品ごとに rank の小さい順)を、id の順に写す
        usort($rows, function ($a, $b) {
            return [(int) $a['product_id'], (int) $a['rank']] <=> [(int) $b['product_id'], (int) $b['rank']];
        });

        $id = 1;
        foreach ($rows as $r) {
            $comment = (string) ($r['comment'] ?? '');
            $this->insertRow($em, 'plg_related_product', [
                'id' => $id++,
                'product_id' => (int) $r['product_id'],
                'child_product_id' => (int) $r['recommend_product_id'],
                'content' => $comment !== '' ? mb_substr($comment, 0, 4000) : null,
                'discriminator_type' => 'relatedproduct',
            ]);
        }
        $this->setSeq($em, 'plg_related_product', 'id');
        if ($rows) {
            $this->messages[] = sprintf('関連商品を %d 件移しました。', count($rows));
        }
    }

    private function migrateMailmagaTemplate(Connection $em, string $csvDir): void
    {
        if (!$this->hasTable($em, 'plg_mailmaga_template')) {
            return;
        }
        $this->dataMigrationService->resetTable($em, 'plg_mailmaga_template');

        $count = 0;
        foreach ($this->readCsv($csvDir . 'dtb_mailmaga_template.csv') as $r) {
            if (!empty($r['del_flg'])) {
                continue;
            }
            $body = (string) ($r['body'] ?? '');
            // 2.x の mail_method: 1 = HTML、2 = テキスト
            $isHtml = ((int) ($r['mail_method'] ?? 2)) === 1;
            $this->insertRow($em, 'plg_mailmaga_template', [
                'template_id' => (int) $r['template_id'],
                'subject' => mb_substr((string) ($r['subject'] ?? ''), 0, 255),
                'body' => $isHtml ? trim(html_entity_decode(strip_tags($body), ENT_QUOTES, 'UTF-8')) : $body,
                'html_body' => $isHtml ? $body : null,
                'create_date' => $this->date($r['create_date'] ?? null),
                'update_date' => $this->date($r['update_date'] ?? null),
                'discriminator_type' => 'mailmagazinetemplate',
            ]);
            $count++;
        }
        $this->setSeq($em, 'plg_mailmaga_template', 'template_id');
        if ($count > 0) {
            $this->messages[] = sprintf('メルマガのテンプレートを %d 件移しました。', $count);
        }
    }

    /** @var array<string, array<string, true>> */
    private $columnCache = [];

    /**
     * 移す先のテーブルにある列だけを入れる(プラグインの版で列が違っても落ちないように)。
     */
    private function insertRow(Connection $em, string $table, array $data): void
    {
        if (!isset($this->columnCache[$table])) {
            $this->columnCache[$table] = [];
            foreach ($em->getSchemaManager()->listTableColumns($table) as $c) {
                $this->columnCache[$table][$c->getName()] = true;
            }
        }
        $em->insert($table, array_intersect_key($data, $this->columnCache[$table]));
    }

    /**
     * 1 行目を見出しにして、行の配列を返す。ファイルが無い・空なら空の配列。
     */
    private function readCsv(string $path): array
    {
        if (!is_file($path) || filesize($path) === 0) {
            return [];
        }
        $rows = [];
        if (($handle = fopen($path, 'r')) === false) {
            return [];
        }
        $key = fgetcsv($handle);
        if ($key === false) {
            fclose($handle);
            return [];
        }
        // phpMyAdmin の CSV の余計な空白を取る
        $key = array_map('trim', $key);
        $size = count($key);
        while (($row = fgetcsv($handle)) !== false) {
            if (count($row) !== $size) {
                continue;
            }
            $rows[] = $this->dataMigrationService->convertNULL(array_combine($key, $row));
        }
        fclose($handle);

        return $rows;
    }

    /**
     * @return array<int, true>
     */
    private function ids(Connection $em, string $table): array
    {
        if (!$this->hasTable($em, $table)) {
            return [];
        }
        $ids = [];
        foreach ($em->fetchFirstColumn('SELECT id FROM ' . $em->quoteIdentifier($table)) as $id) {
            $ids[(int) $id] = true;
        }

        return $ids;
    }

    private function hasTable(Connection $em, string $table): bool
    {
        return $em->getSchemaManager()->tablesExist([$table]);
    }

    private function hasColumn(Connection $em, string $table, string $column): bool
    {
        if (!$this->hasTable($em, $table)) {
            return false;
        }
        foreach ($em->getSchemaManager()->listTableColumns($table) as $c) {
            if ($c->getName() === $column) {
                return true;
            }
        }

        return false;
    }

    private function date(?string $value): string
    {
        if ($value === null || $value === '' || strpos($value, '0000-00-00') === 0) {
            return date('Y-m-d H:i:s');
        }

        // 2.x の値はマイクロ秒つきのことがある
        return substr($value, 0, 19);
    }

    /**
     * PostgreSQL の連番を、入れた行の次から始まるように合わせる。
     */
    private function setSeq(Connection $em, string $table, string $pk): void
    {
        if ($em->getDatabasePlatform()->getName() !== 'postgresql') {
            return;
        }
        $seq = $table . '_' . $pk . '_seq';
        if (!$em->fetchOne('SELECT count(*) FROM pg_class WHERE relname = ?', [$seq])) {
            return;
        }
        $max = $em->fetchOne('SELECT coalesce(max(' . $em->quoteIdentifier($pk) . '), 0) + 1 FROM ' . $em->quoteIdentifier($table));
        $em->executeStatement('SELECT setval(?, ?, false)', [$seq, $max]);
    }
}
