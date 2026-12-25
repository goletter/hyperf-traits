<?php

declare(strict_types=1);

namespace Goletter\Traits\Tests;

use Goletter\Traits\BatchUpdateOrCreateTrait;
use Goletter\Traits\SyncHasManyRelation;
use Hyperf\Context\ApplicationContext;
use Hyperf\Database\ConnectionResolver;
use Hyperf\Database\ConnectionResolverInterface;
use Hyperf\Database\Model\Model;
use Hyperf\Database\MySqlConnection;
use Hyperf\Database\Connection;
use Hyperf\DbConnection\Db;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class RegressionTest extends TestCase
{
    private PDO $sqlite;

    protected function setUp(): void
    {
        $this->sqlite = new PDO('sqlite::memory:');
        $this->sqlite->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $this->sqlite->exec("CREATE TABLE children (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER, name TEXT DEFAULT 'default')");
        $this->sqlite->exec('INSERT INTO parents VALUES (1), (2)');
        $this->sqlite->exec("INSERT INTO children VALUES (10, 1, 'own'), (20, 2, 'other')");
        $resolver = new ConnectionResolver(['default' => new Connection($this->sqlite)]);
        $resolver->setDefaultConnection('default');
        \Hyperf\Database\Model\Register::setConnectionResolver($resolver);
    }

    public function testForeignChildIsRejectedBeforeAnyWriteOrDelete(): void
    {
        try {
            ParentRecord::find(1)->syncHasMany('children', [
                ['id' => 10, 'name' => 'changed'],
                ['id' => 20, 'name' => 'hijacked'],
            ]);
            self::fail('Expected ownership validation to fail');
        } catch (InvalidArgumentException) {
            self::assertSame('own', ChildRecord::find(10)->name);
            self::assertSame('other', ChildRecord::find(20)->name);
            self::assertSame(2, ChildRecord::count());
        }
    }

    public function testMissingChildIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ParentRecord::find(1)->syncHasMany('children', [['id' => 999]]);
    }

    public function testEmptyWhitelistDoesNotAllowInputFields(): void
    {
        ParentRecord::find(1)->syncHasMany('children', [['id' => 10, 'name' => 'changed', 'parent_id' => 2]], []);
        self::assertSame('own', ChildRecord::find(10)->name);
        self::assertSame(1, (int) ChildRecord::find(10)->parent_id);
    }

    public function testWhitelistCannotReparentChild(): void
    {
        ParentRecord::find(1)->syncHasMany('children', [['id' => 10, 'name' => 'changed', 'parent_id' => 2]], ['id', 'parent_id', 'name']);
        self::assertSame('changed', ChildRecord::find(10)->name);
        self::assertSame(1, (int) ChildRecord::find(10)->parent_id);
    }

    public function testCreateIgnoresForeignKeyAndNormalSyncDeletesOmittedChildren(): void
    {
        ParentRecord::find(1)->syncHasMany('children', [['name' => 'new', 'parent_id' => 2]]);
        self::assertNull(ChildRecord::find(10));
        self::assertNotNull(ChildRecord::find(20));
        $child = ChildRecord::where('name', 'new')->first();
        self::assertSame(1, (int) $child->parent_id);
    }

    public function testEmptyWhitelistAlsoAppliesToNewChildren(): void
    {
        ParentRecord::find(1)->syncHasMany('children', [['name' => 'blocked', 'parent_id' => 2]], []);
        self::assertSame('default', ChildRecord::where('parent_id', 1)->first()->name);
    }

    public function testUpsertBindsValuesAndQuotesIdentifiers(): void
    {
        $pdo = $this->createMock(PDO::class);
        $statement = $this->createMock(PDOStatement::class);
        $bound = [];
        $statement->method('bindValue')->willReturnCallback(function ($position, $value, $type) use (&$bound): bool {
            $bound[$position] = $value;
            return true;
        });
        $statement->method('execute')->willReturn(true);
        $statement->method('rowCount')->willReturn(1);
        $pdo->expects(self::once())->method('prepare')->with(
            'INSERT INTO `order` (`code`,`select`,`enabled`,`nullable`) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE `select`=VALUES(`select`),`enabled`=VALUES(`enabled`)'
        )->willReturn($statement);
        $this->installDb($pdo);
        $text = "quote' and backslash\\ and 中文";
        BatchFixture::batchUpdateOrCreate('order', [['code' => 'a', 'select' => $text, 'enabled' => false, 'nullable' => null]], ['code'], ['select', 'enabled']);
        self::assertSame(['a', $text, 0, null], array_values($bound));
    }

    public function testDeadlockStillRetriesPreparedWrite(): void
    {
        $pdo = $this->createMock(PDO::class);
        $statement = $this->createMock(PDOStatement::class);
        $pdo->expects(self::exactly(2))->method('prepare')->willReturn($statement);
        $statement->method('bindValue')->willReturn(true);
        $attempts = 0;
        $statement->method('execute')->willReturnCallback(function () use (&$attempts): bool {
            if (++$attempts === 1) {
                $exception = new PDOException('Deadlock');
                $exception->errorInfo = ['40001', 1213, 'Deadlock'];
                throw $exception;
            }
            return true;
        });
        $this->installDb($pdo);
        BatchFixture::batchUpdateOrCreate('reports', [['code' => 'a']], ['code'], ['code']);
        self::assertSame(2, $attempts);
    }

    private function installDb(PDO $pdo): void
    {
        $resolver = new ConnectionResolver(['default' => new MySqlConnection($pdo)]);
        $resolver->setDefaultConnection('default');
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnMap([
            [Db::class, new Db($container)],
            [ConnectionResolverInterface::class, $resolver],
        ]);
        ApplicationContext::setContainer($container);
    }
}

class ParentRecord extends Model
{
    use SyncHasManyRelation;
    protected ?string $table = 'parents';
    public bool $timestamps = false;

    public function children()
    {
        return $this->hasMany(ChildRecord::class, 'parent_id');
    }
}

class ChildRecord extends Model
{
    protected ?string $table = 'children';
    public bool $timestamps = false;

    public function fillDb(array $data)
    {
        foreach ($data as $key => $value) {
            $this->setAttribute($key, $value);
        }
        return $this;
    }
}

class BatchFixture
{
    use BatchUpdateOrCreateTrait;
}
