<?php
namespace MysqlToGoogleBigQuery\Services;

use Doctrine\DBAL\Types\Types;
use MysqlToGoogleBigQuery\Config\EnvironmentLoader;
use MysqlToGoogleBigQuery\Database\BigQuery;
use MysqlToGoogleBigQuery\Database\Mysql;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class SyncService
{
    protected $bigQuery;
    protected $currentJob;
    protected $mysql;

    public function __construct(BigQuery $bigQuery, Mysql $mysql)
    {
        $this->bigQuery = $bigQuery;
        $this->mysql = $mysql;
    }

    /**
     * Create a BigQuery table using MySQL table schema
     * @param  string $databaseName         Database name
     * @param  string $tableName            Table name
     * @param  string $bigQueryTableName    BigQuery Table name
     * @param  OutputInterface $output      Output
     * @param  array  $ignoreColumns        Ignore columns from syncing
     * @param  string|null $partitionType   Partition granularity (null = unpartitioned)
     */
    protected function createTable(
        string $databaseName,
        string $tableName,
        string $bigQueryTableName,
        OutputInterface $output,
        array $ignoreColumns = [],
        ?string $partitionType = null
    ) {
        $mysqlTableColumns = $this->mysql->getTableColumns($databaseName, $tableName);

        if ($partitionType !== null) {
            $partitionColumn = $this->bigQuery->getPartitionColumn($mysqlTableColumns, $ignoreColumns);

            if ($partitionColumn === null) {
                // Not an error: the table syncs fine, its queries just scan it whole
                $output->writeln(
                    '<fg=yellow>Warning: no usable "' . BigQuery::PARTITION_COLUMN . '" column ' .
                    '(missing, ignored or not a date): the table is created without partitioning.</>'
                );
                $partitionType = null;
            } else {
                $output->writeln(
                    '<fg=green>Partitioning by "' . $partitionColumn . '" (' . $partitionType . ')</>'
                );
            }
        }

        $this->bigQuery->createTable($bigQueryTableName, $mysqlTableColumns, $partitionType);
    }

    /**
     * Execute the service, syncing MySQL and BigQuery table
     * @param  string          $databaseName          Database Name
     * @param  string          $tableName             Table Name
     * @param  string          $bigQueryTableName     Table Name
     * @param  bool            $createTable           If BigQuery table doesn't exists, create
     * @param  bool            $deleteTable           If BigQuery table exists, delete and recreate
     * @param  string          $orderColumn           Column to sort and compare result sets
     * @param  array           $ignoreColumns         Ignore columns from syncing
     * @param  OutputInterface $output                Output
     * @param  bool            $noData                Only handle the schema, copy no rows
     * @param  bool            $unbuffered            Full dump streaming the MySQL table
     * @param  string|null     $partitionType         --partition-type, overriding PARTITION_TYPE
     * @param  bool            $uniqueOrderColumn     The order column never repeats: resume after its
     *                                                last value instead of deleting and recopying it
     */
    public function execute(
        string $databaseName,
        string $tableName,
        string $bigQueryTableName,
        bool $createTable,
        bool $deleteTable,
        $orderColumn,
        array $ignoreColumns,
        OutputInterface $output,
        bool $noData = false,
        bool $unbuffered = false,
        ?string $partitionType = null,
        bool $uniqueOrderColumn = false
    ) {
        if ($uniqueOrderColumn && !$orderColumn) {
            throw new \InvalidArgumentException(
                '--unique-order-column requires --order-column: it describes the column the sync resumes by.'
            );
        }

        if ($unbuffered && !$deleteTable) {
            // The unbuffered mode re-dumps the whole table; without an explicit
            // opt-in a cron re-run would silently duplicate every row
            throw new \InvalidArgumentException(
                '--un-buffer re-dumps the whole table and requires --delete-table. ' .
                'The reload is atomic (WRITE_TRUNCATE): the table is replaced on job commit, never left empty.'
            );
        }

        // Resolved up front, like the created_at check below: an invalid value
        // must fail before the destructive --delete-table
        $partitionTypeOption = $partitionType;
        $partitionType = $this->bigQuery->getPartitionType($bigQueryTableName, $partitionTypeOption);

        // Validate before the destructive --delete-table below: a table that
        // can't be synced incrementally must not lose its BigQuery data first
        if (!$unbuffered && $orderColumn) {
            $this->assertCreatedAtIsUsable($databaseName, $tableName, $ignoreColumns);

            if ($uniqueOrderColumn) {
                $this->assertOrderColumnIsUnique($databaseName, $tableName, $orderColumn);
            }
        }

        if ($deleteTable) {
            if ($unbuffered) {
                // No physical delete: the load job runs with WRITE_TRUNCATE and
                // atomically replaces the data, so there is no window where the
                // table is missing or empty. Note the existing schema is kept;
                // to pick up MySQL schema changes run a buffered --delete-table.
                $output->writeln(
                    '<fg=yellow>Warning: with --un-buffer the table is NOT recreated: ' .
                    'only the data is replaced (atomic WRITE_TRUNCATE), the existing schema is kept. ' .
                    'To regenerate the schema run --delete-table without --un-buffer.</>'
                );
                $createTable = true;
            } else {
                // Delete the BigQuery Table before any operation
                if ($this->bigQuery->tableExists($bigQueryTableName)) {
                    $this->bigQuery->deleteTable($bigQueryTableName);
                }

                // Create the table after deleting
                $createTable = true;
            }
        }

        if (!$this->bigQuery->tableExists($bigQueryTableName)) {
            if (!$createTable) {
                throw new \Exception('BigQuery table ' . $bigQueryTableName . ' not found');
            }
            $output->writeln("<fg=green>Creating table: " . $tableName."</>");
            $this->createTable($databaseName, $tableName, $bigQueryTableName, $output, $ignoreColumns, $partitionType);
        }
        else
        {
            $output->writeln("<fg=green>We will not create a table</>");

            if ($partitionTypeOption !== null && trim($partitionTypeOption) !== '') {
                // An existing table keeps the partitioning it was created with
                $output->writeln(
                    '<fg=yellow>Warning: --partition-type only applies when the table is created; ' .
                    'to repartition it run --delete-table (without --un-buffer).</>'
                );
            }
        }

        if ( $noData )
        {
          $output->writeln("<fg=green>No data specified, will not sync data.</>");
          return;
        }

        if (!$unbuffered && $orderColumn) {
            $output->writeln('<fg=green>Using order column "' . $orderColumn . '"</>');

            $mysqlMaxColumnValue = $this->mysql->getMaxColumnValue($databaseName, $tableName, $orderColumn);
            $bigQueryMaxColumnValue = $this->bigQuery->getMaxColumnValue($bigQueryTableName, $orderColumn);

            if (strcmp($this->orderValueToString($mysqlMaxColumnValue), $this->orderValueToString($bigQueryMaxColumnValue)) === 0) {
                $output->writeln('<fg=green>Already synced!</>');
                return;
            }

            // BigQuery holds rows MySQL doesn't have. Checked before any DELETE:
            // going on would report "Already synced" on every run or, without
            // --unique-order-column, delete the newest BigQuery rows run by run
            if ($bigQueryMaxColumnValue && $this->isAheadOf($bigQueryMaxColumnValue, $mysqlMaxColumnValue)) {
                throw new \Exception(
                    'The BigQuery table \'' . $bigQueryTableName . '\' is ahead of MySQL: its highest "' .
                    $orderColumn . '" is "' . $this->orderValueToString($bigQueryMaxColumnValue) .
                    '", but the highest in the MySQL table \'' . $tableName . '\' is "' .
                    ($this->orderValueToString($mysqlMaxColumnValue) ?: '(empty)') . '". The sync stops instead of reporting ' .
                    '"Already synced". Check that the configuration points to the right database and ' .
                    'that no cleanup removed the newest MySQL rows.'
                );
            }

            /**
             * Nothing to delete on a empty table
             */
            if ($bigQueryMaxColumnValue && $uniqueOrderColumn) {
                // That value belongs to a single row, which is already there:
                // no siblings can be missing, so the DELETE (billed for the
                // whole partition) and the second MAX() are not needed
                $output->writeln('<fg=green>Syncing from "' . $bigQueryMaxColumnValue . '"</>');
            } elseif ($bigQueryMaxColumnValue) {
                /**
                 * Delete latest values, there are no primary keys in bigQuery so we miss some values
                 */
                $output->writeln(
                    '<fg=yellow>Cleaning "' . $bigQueryTableName . '" for "' .
                    $orderColumn . '" = "' . $bigQueryMaxColumnValue . '"</>'
                );
                $this->bigQuery->deleteColumnValue($bigQueryTableName, $orderColumn, $bigQueryMaxColumnValue);

                /**
                 * Now get the latest "real" value
                 */
                $bigQueryMaxColumnValue = $this->bigQuery->getMaxColumnValue($bigQueryTableName, $orderColumn);

                if (!$bigQueryMaxColumnValue) {
                    // The dedup DELETE emptied the window (it held a single
                    // order value): same risk as below, resuming from scratch
                    // is only safe if the whole table is empty
                    $this->assertBigQueryTableIsEmpty($bigQueryTableName);

                    $bigQueryMaxColumnValue = false;
                }

                $output->writeln('<fg=green>Syncing from "' . $bigQueryMaxColumnValue . '"</>');
            } else {
                // The filtered MAX is NULL: either the BigQuery table really is
                // empty, or its rows all fall outside the created_at lookback
                // window (a quiet table, or a cron down longer than the window).
                // Telling both apart matters: treating a populated table as
                // empty skips the dedup DELETE and re-inserts the whole MySQL
                // table on top of the existing rows, duplicating everything.
                $this->assertBigQueryTableIsEmpty($bigQueryTableName);

                $bigQueryMaxColumnValue = false;
            }
        } else {
            $bigQueryMaxColumnValue = false;
        }

        if ( !$unbuffered )
        {
            	$mysqlCountTableRows = $this->mysql->getCountTableRows($databaseName, $tableName, $orderColumn, $bigQueryMaxColumnValue);
        }
        // The unbuffered full dump doesn't diff row counts, skip the metadata query
        $bigQueryCountTableRows = ($orderColumn || $unbuffered) ? 0 : $this->bigQuery->getCountTableRows($bigQueryTableName, $orderColumn);

        if ( !$unbuffered )
        {
            $rowsDiff = $mysqlCountTableRows - $bigQueryCountTableRows;

            // We don't need to sync
            if ($rowsDiff <= 0) {
                $output->writeln('<fg=green>Already synced!</>');
                return;
            } else {
                $output->writeln('<fg=green>Syncing ' . $rowsDiff . ' rows</>');
            }
        }

        $maxRowsPerBatch = (isset($_ENV['MAX_ROWS_PER_BATCH'])) ? $_ENV['MAX_ROWS_PER_BATCH'] : 600000;

        if ( $unbuffered )
        {
            $output->writeln('<fg=green>Starting unbuffered copy..</>');
            $this->sendBatchUnbuffered(
                    $databaseName,
                    $tableName,
                    $bigQueryTableName,
                    $ignoreColumns
                    );
                    $output->writeln('<fg=green>Synced!</>');
        }
        else
        {
            $batches = ceil($rowsDiff / $maxRowsPerBatch);
            $output->writeln('<info>Sending ' . $batches . ' batches of ' . $maxRowsPerBatch . ' rows/batch</info>');
            $progress = new ProgressBar($output, $batches);

            for ($i = 0; $i < $batches; $i++) {
                $offset = $bigQueryCountTableRows + ($i * $maxRowsPerBatch);

                $this->sendBatch(
                    $databaseName,
                    $tableName,
                    $bigQueryTableName,
                    $ignoreColumns,
                    $offset,
                    $maxRowsPerBatch,
                    $bigQueryMaxColumnValue,
                    $orderColumn
                );
                $progress->advance();
            }
            $output->writeln('<fg=green>Synced!</>');
            $progress->finish();
        }
    }

    /**
     * The incremental path filters its BigQuery queries by created_at (see
     * BigQuery::getMaxColumnValue/deleteColumnValue). Fail early with a clear
     * error instead of an opaque BigQuery one mid-sync.
     *
     * @param  string $databaseName          Database name
     * @param  string $tableName             Table name
     * @param  array  $ignoreColumns         Ignore columns from syncing
     */
    protected function assertCreatedAtIsUsable(string $databaseName, string $tableName, array $ignoreColumns)
    {
        if (in_array('created_at', $ignoreColumns)) {
            throw new \Exception(
                'The column \'created_at\' is being excluded with --ignore-column, but the ' .
                'incremental sync (--order-column) requires it in the BigQuery table for its ' .
                'time filter. Remove it from the ignored columns or use --un-buffer with --delete-table.'
            );
        }

        $mysqlColumns = $this->mysql->getTableColumns($databaseName, $tableName);
        if (!array_key_exists('created_at', $mysqlColumns)) {
            throw new \Exception(
                'Table \'' . $tableName . '\' has no \'created_at\' column, required by the ' .
                'incremental sync time filter (--order-column). Add the column or use ' .
                '--un-buffer with --delete-table for a full dump.'
            );
        }
    }

    /**
     * Whether the BigQuery max of the order column is past the MySQL one.
     *
     * Numbers compare as numbers ("999" is not past "1000", as strcmp would
     * say) and dates as dates ("2026-12-16 00:00:00" is not past "2026-12-16").
     * A value that can't be compared reliably is never reported as ahead.
     *
     * @param  mixed $bigQueryValue          BigQuery MAX() of the order column
     * @param  mixed $mysqlValue             MySQL MAX() of the order column (null = empty table)
     * @return bool
     */
    protected function isAheadOf($bigQueryValue, $mysqlValue): bool
    {
        if ($mysqlValue === null || $mysqlValue === false) {
            return true;
        }

        if ($bigQueryValue instanceof \DateTimeInterface) {
            $bigQueryValue = $bigQueryValue->format('Y-m-d H:i:s');
        }

        if (!is_scalar($bigQueryValue) || !is_scalar($mysqlValue)) {
            return false;
        }

        if (is_numeric($bigQueryValue) && is_numeric($mysqlValue)) {
            return $bigQueryValue + 0 > $mysqlValue + 0;
        }

        $bigQueryTime = strtotime((string) $bigQueryValue);
        $mysqlTime = strtotime((string) $mysqlValue);

        if ($bigQueryTime !== false && $mysqlTime !== false) {
            return $bigQueryTime > $mysqlTime;
        }

        return strcmp((string) $bigQueryValue, (string) $mysqlValue) > 0;
    }

    /**
     * Order column value as text: MAX() is null/false on an empty table and
     * may come back from BigQuery as a DateTime
     *
     * @param  mixed $value                  MAX() of the order column
     * @return string
     */
    protected function orderValueToString($value): string
    {
        if ($value === null || $value === false) {
            return '';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return is_scalar($value) ? (string) $value : get_debug_type($value);
    }

    /**
     * Guard for --unique-order-column: resuming after a value that repeats
     * would silently skip its rows that were not copied yet.
     *
     * @param  string $databaseName          Database name
     * @param  string $tableName             Table name
     * @param  string $orderColumn           Column to order by
     */
    protected function assertOrderColumnIsUnique(string $databaseName, string $tableName, string $orderColumn)
    {
        if (!$this->mysql->isUniqueColumn($databaseName, $tableName, $orderColumn)) {
            throw new \InvalidArgumentException(
                'The column \'' . $orderColumn . '\' is not unique in the table \'' . $tableName . '\': ' .
                '--unique-order-column needs a primary key or a unique index on that column alone. ' .
                'Without it, rows sharing the last synced value could be skipped. Remove the option.'
            );
        }
    }

    /**
     * Guard for the "no rows inside the lookback window" case: syncing from
     * scratch is only safe if the BigQuery table is really empty.
     *
     * @param  string $bigQueryTableName     BigQuery Table name
     */
    protected function assertBigQueryTableIsEmpty(string $bigQueryTableName)
    {
        // false (table missing from the dataset metadata) counts as empty
        $bigQueryCountTableRows = $this->bigQuery->getCountTableRows($bigQueryTableName);

        if ($bigQueryCountTableRows > 0) {
            throw new \Exception(
                'The BigQuery table \'' . $bigQueryTableName . '\' has ' . $bigQueryCountTableRows .
                ' rows, but none of them are inside the created_at lookback window (' .
                $this->bigQuery->getCreatedAtLookback($bigQueryTableName) . '), so the incremental ' .
                'sync cannot tell where to resume. Continuing would re-insert the whole MySQL table ' .
                'on top of the existing rows and duplicate them. Widen the window with ' .
                'CREATED_AT_LOOKBACK_<TABLE> / CREATED_AT_LOOKBACK so it reaches the newest rows, ' .
                'or reload the table with --un-buffer --delete-table.'
            );
        }
    }

    /**
     * Path of the temporary newline-delimited JSON file of a table
     *
     * A relative CACHE_DIR is resolved against the directory of the loaded
     * .env, so it doesn't depend on the working directory either
     *
     * @param  string $tableName             Table name
     * @return string                        Path of the temp JSON file
     */
    protected function getJsonFilePath(string $tableName): string
    {
        $cacheDir = (isset($_ENV['CACHE_DIR']) && trim($_ENV['CACHE_DIR']) !== '')
            ? EnvironmentLoader::resolvePath(trim($_ENV['CACHE_DIR']))
            : __DIR__ . '/../../cache';

        return rtrim($cacheDir, '/') . '/' . $tableName;
    }

    /**
     * Send a batch of data
     * @param  string $databaseName          Database name
     * @param  string $tableName             Table name
     * @param  string $bigQueryTableName     BigQuery Table name
     * @param  array  $ignoreColumns         Ignore columns from syncing
     * @param  int    $offset                Initial MySQL rows offset
     * @param  int    $limit                 MySQL rows limit, per batch
     * @param  mixed  $orderColumnOffset     Value to start from on the order column (false = no offset)
     * @param  string|null $orderColumn      Column to order by (null = no ordering)
     */
    protected function sendBatch(
        string $databaseName,
        string $tableName,
        string $bigQueryTableName,
        array $ignoreColumns,
        int $offset,
        int $limit,
        $orderColumnOffset = false,
        $orderColumn = null
    ) {
        $mysqlConnection = $this->mysql->getConnection($databaseName);
        $mysqlPlatform = $mysqlConnection->getDatabasePlatform();
        $mysqlTableColumns = $this->mysql->getTableColumns($databaseName, $tableName);

        $jsonFilePath = $this->getJsonFilePath($tableName);

        if (file_exists($jsonFilePath)) {
            unlink($jsonFilePath);
        }

        $json = fopen($jsonFilePath, 'a+');

        try {
            if ($orderColumn) {
                if ($orderColumnOffset) {
                    $mysqlQueryResult = $mysqlConnection->executeQuery(
                        'SELECT * FROM `' . $tableName . '`' .
                        ' WHERE ' . $orderColumn . ' > "' . $orderColumnOffset . '"' .
                        ' ORDER BY ' . $orderColumn .
                        ' LIMIT '. $offset . ', ' . $limit
                    );
                } else {
                    $mysqlQueryResult = $mysqlConnection->executeQuery(
                        'SELECT * FROM `' . $tableName . '` ORDER BY ' . $orderColumn . ' LIMIT '. $offset . ', ' . $limit
                    );
                }
            } else {
                $mysqlQueryResult = $mysqlConnection->executeQuery('SELECT * FROM `' . $tableName . '` LIMIT ' . $offset . ', ' . $limit);
            }

            while ($row = $mysqlQueryResult->fetchAssociative()) {
                $row = $this->processRow($mysqlTableColumns, $mysqlPlatform, $ignoreColumns, $row);

                // Google BigQuery needs JSON new line delimited file
                // Each line of the file will be each MySQL row converted to JSON
                fwrite($json, json_encode($row) . PHP_EOL);
            }

            // Rewind to the beginning of the JSON file
            rewind($json);

            // We have a job running, waits to send the next
            if ($this->currentJob) {
                $this->waitJob($this->currentJob);
            }

            // Send JSON to BigQuery
            $job = $this->bigQuery->loadFromJson($json, $bigQueryTableName);

            // This is the first job, waits for a first success to continue
            if (! $this->currentJob) {
                $this->waitJob($job);
            }

            $this->currentJob = $job;
        } finally {
            // Always clean the temp JSON up, even if the load job failed
            if (file_exists($jsonFilePath)) {
                unlink($jsonFilePath);
            }
        }
    }

    /**
     * Process one record of data
     *
     * @param  string $mysqlTableColumns     The columns in the mysql record
     * @param  string $mysqlPlatform         The platform from the database connection
     * @param  array  $ignoreColumns         Ignore columns from syncing
     * @param  array $row                    The record pulled from mysql
     */
    protected function processRow($mysqlTableColumns, $mysqlPlatform, $ignoreColumns, $row)
    {
        foreach ($row as $key => $value) {
            // Ignore the column
            if (in_array($key, $ignoreColumns)) {
                unset($row[$key]);
                continue;
            }

            // Convert to PHP values, BigQuery requires the correct types on JSON, uppercase is not supported by
            // BigQuery - make keys lowercase
            $type = $mysqlTableColumns[strtolower($key)]->getType();

            if ($type->getName() !== Types::STRING
                && $type->getName() !== Types::TEXT
            ) {
                $row[$key] = $type->convertToPhpValue($value, $mysqlPlatform);
            }

            if (is_string($row[$key])) {
                $encoding = mb_detect_encoding($value, null, true);
                if ($encoding !== false) {
                    $row[$key] = mb_convert_encoding($row[$key], 'UTF-8', $encoding);
                }
            }
        }
        return $row;
    }

    /**
     * Send a batch of data UNBUFFERED
     *
     * https://www.php.net/manual/en/mysqlinfo.concepts.buffering.php
     *
     * @param  string $databaseName          Database name
     * @param  string $tableName             Table name
     * @param  string $bigQueryTableName     BigQuery Table name
     * @param  array  $ignoreColumns         Ignore columns from syncing
     */
    protected function sendBatchUnbuffered(
        string $databaseName,
        string $tableName,
        string $bigQueryTableName,
        array $ignoreColumns
    ) {
        $mysqlConnection = $this->mysql->getConnection($databaseName);

        $mysqlPlatform = $mysqlConnection->getDatabasePlatform();
        $mysqlTableColumns = $this->mysql->getTableColumns($databaseName, $tableName);

        $jsonFilePath = $this->getJsonFilePath($tableName);

        if (file_exists($jsonFilePath)) {
            unlink($jsonFilePath);
        }

        $json = fopen($jsonFilePath, 'a+');

        try {
            // Run the unbuffered SELECT directly on the native PDO, NOT through the
            // DBAL/facile-it connection. facile-it wraps executeQuery() in a retry
            // loop that, on a "MySQL server has gone away", closes the connection
            // and reconnects with a fresh PDO — that new PDO would NOT carry the
            // MYSQL_ATTR_USE_BUFFERED_QUERY=false set below, so the query would run
            // buffered and load the whole table into memory. Issuing it on the same
            // PDO we set the attribute on keeps the stream truly unbuffered; a dead
            // connection here fails loudly instead of silently buffering.
            $pdo = $mysqlConnection->getNativeConnection();
            $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

            $mysqlQueryResult = $pdo->query('SELECT * FROM `' . $tableName . '`');

            while ($row = $mysqlQueryResult->fetch(\PDO::FETCH_ASSOC)) {
                $row = $this->processRow($mysqlTableColumns, $mysqlPlatform, $ignoreColumns, $row);

                // Google BigQuery needs JSON new line delimited file
                // Each line of the file will be each MySQL row converted to JSON
                fwrite($json, json_encode($row) . PHP_EOL);
            }

            // Rewind to the beginning of the JSON file
            rewind($json);

            // Full dump: replace the table data atomically (WRITE_TRUNCATE) so
            // re-runs never duplicate rows and the table is never left empty
            $job = $this->bigQuery->loadFromJson($json, $bigQueryTableName, true);

            $this->waitJob($job);
        } finally {
            // Always clean the temp JSON up, even if the load job failed
            if (file_exists($jsonFilePath)) {
                unlink($jsonFilePath);
            }
        }
    }


    /**
     * Wait for a BigQuery Job
     * @param  \Google\Cloud\BigQuery\Job $job BigQuery Job
     */
    protected function waitJob($job)
    {
        // google/cloud-bigquery keeps the job location in its identity, so
        // polling works natively against regional (non-US/EU) datasets
        $job->waitUntilComplete();

        $jobInfo = $job->info();
        $errors = [];

        if (array_key_exists('errors', $jobInfo['status'])
            && is_array($jobInfo['status']['errors'])
            && count($jobInfo['status']['errors']) > 0
        ) {
            foreach ($jobInfo['status']['errors'] as $error) {
                $errors[] = $error['message'];
            }

            throw new \Exception('BigQuery replied with errors: ' . PHP_EOL . implode(PHP_EOL, $errors));
        }
    }
}
