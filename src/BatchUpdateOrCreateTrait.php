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

use Hyperf\Coroutine\Coroutine;
use Hyperf\DbConnection\Db;
use PDOException;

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

        // 按唯一键统一获取锁的顺序，减少并发批次之间的交叉等待。
        usort($data, static function (array $left, array $right) use ($uniqueKeys): int {
            foreach ($uniqueKeys as $key) {
                $comparison = strcmp((string) ($left[$key] ?? ''), (string) ($right[$key] ?? ''));
                if ($comparison !== 0) {
                    return $comparison;
                }
            }
            return 0;
        });

        // 标识符交给数据库 Grammar 引用，所有数据通过绑定参数传递。
        $connection = Db::connection();
        $grammar = $connection->getQueryGrammar();
        $columns = array_keys($data[0]);
        $bindings = [];
        $values = [];
        foreach ($data as $row) {
            foreach ($columns as $column) {
                $bindings[] = $row[$column];
            }
            $values[] = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
        }

        $updates = [];
        foreach ($updateColumns as $column) {
            $wrapped = $grammar->wrap($column);
            $updates[] = "$wrapped=VALUES($wrapped)";
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES %s ON DUPLICATE KEY UPDATE %s',
            $grammar->wrapTable($table),
            implode(',', $grammar->wrapArray($columns)),
            implode(',', $values),
            implode(',', $updates)
        );

        $pdo = $connection->getPdo();
        // 外层事务遇到死锁必须由调用方整体重试，不能只重试当前语句。
        $inTransaction = $pdo->inTransaction();
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            try {
                $connection->affectingStatement($sql, $bindings);
                return;
            } catch (PDOException $exception) {
                if ($inTransaction || (int) ($exception->errorInfo[1] ?? 0) !== 1213 || $attempt === 5) {
                    throw $exception;
                }

                // 自动提交语句死锁回滚后，指数退避加随机抖动再重试。
                Coroutine::sleep((50 * (2 ** ($attempt - 1)) + random_int(0, 50)) / 1000);
            }
        }
    }
}
