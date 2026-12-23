<?php
namespace MysqlToGoogleBigQuery\Database;

use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;

class Mysql
{
    protected $conn;

    /** @var array<string, Table> Introspected tables, keyed by "<database>.<table>" */
    protected $tables = [];

    /**
     * Configure and connect to MySQL Database
     * @param  string $databaseName      Database name
     * @return Doctrine\DBAL\Connection  Doctrine DBAL Connection
     */
    public function getConnection(string $databaseName)
    {
        // If we are connected, just return the last connection
        if ($this->conn) {
            return $this->conn;
        }

        $connParams = [
            'dbname' => $databaseName,
            'user' => $_ENV['DB_USERNAME'],
            'password' => $_ENV['DB_PASSWORD'],
            'host' => $_ENV['DB_HOST'],
            'charset'  => 'utf8',
            'driver' => 'pdo_mysql',
            // Special doctrine driver, with reconnect attempts support
            'wrapperClass' => \Facile\DoctrineMySQLComeBack\Doctrine\DBAL\Connection::class,
            'driverOptions' => [
                'x_reconnect_attempts' => 9
            ]
        ];

        $this->conn = \Doctrine\DBAL\DriverManager::getConnection($connParams);

        // Replace the DateTime conversion (guard prevents re-registration on repeated calls)
        if (!Type::hasType('bigquerydatetime')) {
            Type::addType('bigquerydatetime', 'MysqlToGoogleBigQuery\Doctrine\BigQueryDateTimeType');
        }
        if (!Type::hasType('bigquerydate')) {
            Type::addType('bigquerydate', 'MysqlToGoogleBigQuery\Doctrine\BigQueryDateType');
        }

        // Map types to classes
        $this->conn->getDatabasePlatform()->registerDoctrineTypeMapping('date', 'bigquerydate');
        $this->conn->getDatabasePlatform()->registerDoctrineTypeMapping('datetime', 'bigquerydatetime');
        $this->conn->getDatabasePlatform()->registerDoctrineTypeMapping('timestamp', 'bigquerydatetime');

        // Add support for MySQL 5.7 JSON type
        $this->conn->getDatabasePlatform()->registerDoctrineTypeMapping('json', 'text');
        $this->conn->getDatabasePlatform()->registerDoctrineTypeMapping('enum', 'text');

        return $this->conn;
    }

    /**
     * Get the number of rows on a table
     *
     * With a column value, counts the rows strictly after it: the same rows
     * SyncService::sendBatch() copies (WHERE column > value)
     *
     * @param  string $databaseName Database name
     * @param  string $tableName    Table name
     * @param  string $columnName   Column name
     * @param  string $columnValue  Column value
     * @return int                  Number of rows
     */
    public function getCountTableRows(string $databaseName, string $tableName, $columnName = null, $columnValue = null)
    {
        if ($columnName && $columnValue) {
            $result = $this->getConnection($databaseName)->executeQuery(
                'SELECT COUNT(*) AS count FROM `' . $tableName . '` WHERE ' . $columnName . ' > "' . $columnValue . '"'
            );
        } else {
            $result = $this->getConnection($databaseName)->executeQuery('SELECT COUNT(*) AS count FROM `' . $tableName . '`');
        }

        while ($row = $result->fetchAssociative()) {
            return (int) $row['count'];
        }

        throw new \Exception('Mysql table ' . $tableName . ' not found');
    }

    /**
     * Get the maximum value of a column of a table
     * @param  string $databaseName Database name
     * @param  string $tableName    Table name
     * @param  string $columnName   Column name
     * @return string               Max value
     */
    public function getMaxColumnValue(string $databaseName, string $tableName, string $columnName)
    {
        $result = $this->getConnection($databaseName)->executeQuery('SELECT MAX(' . $columnName . ') AS columnMax FROM `' . $tableName . '`');

        while ($row = $result->fetchAssociative()) {
            return $row['columnMax'];
        }

        throw new \Exception('Mysql table ' . $tableName . ' not found');
    }

    /**
     * Return the table columns
     *
     * @param  string $databaseName Database name
     * @param  string $tableName    Table name
     * @return array                Array of Doctrine\DBAL\Schema\Column
     */
    public function getTableColumns($databaseName, $tableName)
    {
        return $this->getTable($databaseName, $tableName)->getColumns();
    }

    /**
     * Whether MySQL guarantees that no two rows share a value of the column:
     * it is, on its own, the primary key or a unique index. Being part of a
     * composite one is not enough.
     *
     * @param  string $databaseName Database name
     * @param  string $tableName    Table name
     * @param  string $columnName   Column name
     * @return bool
     */
    public function isUniqueColumn(string $databaseName, string $tableName, string $columnName): bool
    {
        foreach ($this->getTable($databaseName, $tableName)->getIndexes() as $index) {
            $columns = $index->getUnquotedColumns();

            if ($index->isUnique() && count($columns) === 1 && strcasecmp($columns[0], $columnName) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Introspect a table
     *
     * Memoized: introspectTable() costs ~4 information_schema queries and the
     * sync asks for the same schema repeatedly (once to validate, once per
     * batch). The schema is not expected to change mid-sync — processRow()
     * already assumes it.
     *
     * @param  string $databaseName Database name
     * @param  string $tableName    Table name
     * @return Table
     */
    protected function getTable(string $databaseName, string $tableName): Table
    {
        $key = $databaseName . '.' . $tableName;

        return $this->tables[$key] ??= $this->getConnection($databaseName)
            ->createSchemaManager()
            ->introspectTable($tableName);
    }
}
