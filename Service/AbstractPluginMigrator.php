<?php

namespace Plugin\DataMigration43\Service;

use Doctrine\DBAL\Connection;

/**
 * バックアップの CSV を、入っているプラグインのテーブルへ移すときの共通の道具。
 */
abstract class AbstractPluginMigrator
{
    /** @var DataMigrationService */
    protected $dataMigrationService;

    /** @var string[] 移した結果のメッセージ */
    protected $messages = [];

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

    /** @var array<string, array<string, true>> */
    protected $columnCache = [];

    /**
     * 移す先のテーブルにある列だけを入れる(プラグインの版で列が違っても落ちないように)。
     */
    protected function insertRow(Connection $em, string $table, array $data): void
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
    protected function readCsv(string $path): array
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
    protected function ids(Connection $em, string $table): array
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

    protected function hasTable(Connection $em, string $table): bool
    {
        return $em->getSchemaManager()->tablesExist([$table]);
    }

    protected function hasColumn(Connection $em, string $table, string $column): bool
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

    protected function date(?string $value): string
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
    protected function setSeq(Connection $em, string $table, string $pk): void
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
