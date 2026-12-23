<?php
namespace MysqlToGoogleBigQuery\Tests\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Table;
use MysqlToGoogleBigQuery\Database\Mysql;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MysqlTest extends TestCase
{
    private AbstractSchemaManager&MockObject $schemaManager;

    /**
     * Mysql with its connection stubbed out: the schema manager below stands
     * in for the ~4 information_schema queries introspectTable() runs.
     */
    private function mysql(): Mysql
    {
        $this->schemaManager = $this->createMock(AbstractSchemaManager::class);

        $connection = $this->createMock(Connection::class);
        $connection->method('createSchemaManager')->willReturn($this->schemaManager);

        $mysql = $this->getMockBuilder(Mysql::class)
            ->onlyMethods(['getConnection'])
            ->getMock();
        $mysql->method('getConnection')->willReturn($connection);

        return $mysql;
    }

    /**
     * Table double whose getColumns() returns one Column per given name
     */
    private function tableWithColumns(string ...$names): Table&MockObject
    {
        $columns = [];
        foreach ($names as $name) {
            $columns[$name] = $this->createMock(Column::class);
        }

        $table = $this->createMock(Table::class);
        $table->method('getColumns')->willReturn($columns);
        $table->method('getIndexes')->willReturn([]);

        return $table;
    }

    public function testTheSchemaIsIntrospectedOnlyOncePerTable(): void
    {
        $mysql = $this->mysql();

        // A sync asks for the same schema once to validate and once per batch
        $this->schemaManager->expects($this->once())
            ->method('introspectTable')
            ->with('users')
            ->willReturn($this->tableWithColumns('id', 'created_at'));

        $first = $mysql->getTableColumns('mydb', 'users');
        $second = $mysql->getTableColumns('mydb', 'users');

        $this->assertSame($first, $second);
        $this->assertSame(['id', 'created_at'], array_keys($first));
    }

    public function testEachTableGetsItsOwnColumns(): void
    {
        $mysql = $this->mysql();

        $this->schemaManager->expects($this->exactly(2))
            ->method('introspectTable')
            ->willReturnCallback(fn (string $table) => $this->tableWithColumns(
                ...($table === 'users' ? ['id', 'name'] : ['id', 'total'])
            ));

        $this->assertSame(['id', 'name'], array_keys($mysql->getTableColumns('mydb', 'users')));
        $this->assertSame(['id', 'total'], array_keys($mysql->getTableColumns('mydb', 'orders')));

        // Both stay cached afterwards
        $mysql->getTableColumns('mydb', 'users');
        $mysql->getTableColumns('mydb', 'orders');
    }

    public function testTheSameTableInAnotherDatabaseIsIntrospectedAgain(): void
    {
        $mysql = $this->mysql();

        // The cache key is "<database>.<table>": same name, different schema
        $this->schemaManager->expects($this->exactly(2))
            ->method('introspectTable')
            ->willReturn($this->tableWithColumns('id'));

        $mysql->getTableColumns('client_a', 'users');
        $mysql->getTableColumns('client_b', 'users');
    }

    /**
     * @dataProvider indexes
     */
    public function testAColumnIsUniqueOnlyWithAUniqueIndexOfItsOwn(Index $index, bool $expected): void
    {
        $mysql = $this->mysql();

        $this->schemaManager->method('introspectTable')->willReturn(new Table(
            'users',
            [],
            [$index]
        ));

        $this->assertSame($expected, $mysql->isUniqueColumn('mydb', 'users', 'id'));
    }

    public static function indexes(): array
    {
        return [
            'primary key' => [new Index('PRIMARY', ['id'], true, true), true],
            'unique index' => [new Index('u', ['id'], true), true],
            'names are case insensitive' => [new Index('u', ['ID'], true), true],
            'plain index' => [new Index('i', ['id']), false],
            'unique index of another column' => [new Index('u', ['email'], true), false],
            // id repeats once per tenant
            'part of a composite key' => [new Index('PRIMARY', ['id', 'tenant'], true, true), false],
        ];
    }

    public function testColumnsAndUniquenessShareOneIntrospection(): void
    {
        $mysql = $this->mysql();

        $this->schemaManager->expects($this->once())
            ->method('introspectTable')
            ->willReturn($this->tableWithColumns('id', 'created_at'));

        $mysql->getTableColumns('mydb', 'users');
        $mysql->isUniqueColumn('mydb', 'users', 'id');
    }

    public function testTheCountAfterAValueLeavesThatValueOut(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['count' => '19']);

        $connection = $this->createMock(Connection::class);
        // Same comparison as the SELECT in SyncService::sendBatch(): the row
        // holding the value is already in BigQuery and is not copied again
        $connection->expects($this->once())
            ->method('executeQuery')
            ->with('SELECT COUNT(*) AS count FROM `users` WHERE id > "26185237"')
            ->willReturn($result);

        $mysql = $this->getMockBuilder(Mysql::class)
            ->onlyMethods(['getConnection'])
            ->getMock();
        $mysql->method('getConnection')->willReturn($connection);

        $this->assertSame(19, $mysql->getCountTableRows('mydb', 'users', 'id', '26185237'));
    }
}
