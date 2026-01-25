<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */
namespace Goletter\Traits;

use Hyperf\DbConnection\Db;

trait BatchUpdateOrCreateTrait
{
    /**
     * 批量 updateOrCreate
     *
     * @param string $table 表名
     * @param array $data 数据列表
     * @param array $uniqueKeys 唯一键
     * @param array $updateColumns 更新字段
     */
    public static function batchUpdateOrCreate(string $table, array $data, array $uniqueKeys, array $updateColumns)
    {
        if (empty($data)) return;

        // 1️⃣ PHP 层去重合并同批数据
        $uniqueMap = [];
        foreach ($data as $row) {
            $key = implode('||', array_map(fn($k) => $row[$k] ?? '', $uniqueKeys));
            $uniqueMap[$key] = $row; // 同批重复取最后一条，可自定义逻辑
        }
        $data = array_values($uniqueMap);

        // 2️⃣ 构造 SQL
        $columns = array_keys($data[0]);
        $values = [];
        foreach ($data as $row) {
            $rowValues = [];
            foreach ($columns as $col) {
                $value = $row[$col];
                if (is_string($value)) {
                    $rowValues[] = "'" . addslashes($value) . "'";
                } elseif (is_null($value)) {
                    $rowValues[] = 'NULL';
                } else {
                    $rowValues[] = $value;
                }
            }
            $values[] = '(' . implode(',', $rowValues) . ')';
        }

        // 3️⃣ 构造更新字段
        $updates = [];
        foreach ($updateColumns as $col) {
            $updates[] = "$col=VALUES($col)";
        }

        // 4️⃣ 拼接 SQL 并执行
        $sql = sprintf(
            "INSERT INTO %s (%s) VALUES %s ON DUPLICATE KEY UPDATE %s",
            $table,
            implode(',', $columns),
            implode(',', $values),
            implode(',', $updates)
        );

        Db::getPdo()->exec($sql);
    }
}
