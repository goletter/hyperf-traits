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

trait BatchUpdateTrait
{
    public static function batchUpdate(string $table, string $indexColumn, array $data): bool
    {
        if (empty($data)) {
            return false;
        }

        $columns = array_keys($data[0]);
        $cases = [];
        $bindings = [];
        $ids = [];

        foreach ($columns as $column) {
            if ($column === $indexColumn) {
                continue;
            }

            $caseSql = "CASE `{$indexColumn}` ";
            foreach ($data as $row) {
                $caseSql .= 'WHEN ? THEN ? ';
                $bindings[] = $row[$indexColumn];
                $bindings[] = $row[$column];
            }
            $caseSql .= 'END';

            $cases[$column] = "`{$column}` = {$caseSql}";
        }

        foreach ($data as $row) {
            $ids[] = $row[$indexColumn];
        }

        $setSql = implode(', ', $cases);
        $inPlaceholders = implode(', ', array_fill(0, count($ids), '?'));
        $bindings = array_merge($bindings, $ids);

        $sql = "UPDATE `{$table}` SET {$setSql} WHERE `{$indexColumn}` IN ({$inPlaceholders})";

        return Db::update($sql, $bindings) > 0;
    }
}
