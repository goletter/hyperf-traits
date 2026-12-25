<?php

namespace Goletter\Traits;

use Hyperf\Collection\Arr;
use Hyperf\Database\Model\Relations\HasMany;
use InvalidArgumentException;
use RuntimeException;

trait SyncHasManyRelation
{
    /**
     * 同步 hasMany 关系（增、改、删）。
     *
     * @param array|null $fillable null 允许普通字段，[] 不允许任何输入字段；主键和外键始终受保护
     */
    public function syncHasMany(string $relationName, array $items, ?array $fillable = null): void
    {
        $relation = $this->$relationName();
        if (!$relation instanceof HasMany) {
            throw new InvalidArgumentException("Relation '{$relationName}' must be a HasMany relation.");
        }

        $relatedModel = $relation->getRelated();
        $primaryKey = $relatedModel->getKeyName();
        $foreignKey = $relation->getForeignKeyName();

        $relatedModel->getConnection()->transaction(function () use ($relation, $relatedModel, $primaryKey, $foreignKey, $items, $fillable) {
            // 写入前验证所有待更新子项，拒绝不存在或属于其他父记录的 ID。
            $updates = [];
            foreach ($items as $index => $item) {
                if (isset($item[$primaryKey])) {
                    $update = (clone $relation)->whereKey($item[$primaryKey])->first();
                    if ($update === null) {
                        throw new InvalidArgumentException('Cannot sync a child that does not belong to this relation.');
                    }
                    $updates[$index] = $update;
                }
            }

            $keepIds = [];
            foreach ($items as $index => $item) {
                $data = $fillable === null ? $item : Arr::only($item, $fillable);
                unset($data[$primaryKey], $data[$foreignKey]);

                if (isset($updates[$index])) {
                    $child = $updates[$index];
                    $child->fillDb($data);
                    if (!$child->save()) {
                        throw new RuntimeException('Failed to save a related child.');
                    }
                } else {
                    $child = $relatedModel->newInstance();
                    $child->fillDb($data);
                    // 由关联设置外键，忽略输入中伪造的父记录 ID。
                    if ($relation->save($child) === false) {
                        throw new RuntimeException('Failed to create a related child.');
                    }
                }
                $keepIds[] = $child->getKey();
            }

            $existingIds = (clone $relation)->pluck($primaryKey)->toArray();
            $toDeleteIds = array_diff($existingIds, $keepIds);
            if ($toDeleteIds !== []) {
                (clone $relation)->whereIn($primaryKey, $toDeleteIds)->delete();
            }
        });
    }
}
