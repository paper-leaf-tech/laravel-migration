<?php

namespace PaperleafTech\LaravelMigration\Jobs;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PaperleafTech\LaravelMigration\Support\SourceIdentifiers;

/**
 * Plans the chunk jobs for one table and pushes them to the queue.
 *
 * @internal Run it in the command process, never as a queued job: planning a
 * large table outlasts a worker's timeout and the connection's retry_after, and
 * a released planning job re-dispatches chunks it had already pushed.
 */
class MigrationJobSpawner
{
    /**
     * Column types eligible for keyset chunking. Boundary values are inlined
     * into the chunk SQL rather than bound, so restricting to integers makes
     * an (int) cast a complete sanitization story.
     */
    protected const INTEGER_TYPES = [
        'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint',
        'int2', 'int4', 'int8',
    ];

    /**
     * How many chunk jobs are pushed to the queue per statement.
     */
    protected const DISPATCH_BATCH_SIZE = 500;

    public int $totalCount = 0;

    public int $jobCount = 0;

    /**
     * True when the table has neither a primary key nor a non-null unique
     * index, so it is planned as one chunk job. The command reads this to warn
     * that a large table can run out of time or memory as one job.
     */
    public bool $singleChunk = false;

    /**
     * The single column integer primary key used for keyset chunking, or null
     * when the table is not eligible and offset chunking is used instead.
     */
    protected ?string $keyColumn = null;

    /**
     * The base table's key columns: its primary key or, failing that, its
     * best non-null unique index. Used to order the offset chunking fallback.
     * Empty when the table has neither, in which case it runs as one chunk.
     */
    protected array $primaryKeyColumns = [];

    /**
     * Precomputed keyset chunk boundaries, or null when the table falls back
     * to offset chunking. Computed up front because the command needs
     * jobCount before it dispatches anything.
     *
     * @var array<int, array{0: int, 1: int|null}>|null
     */
    protected ?array $boundaries = null;

    /**
     * Schema read from the source, keyed by kind then table. Held on the
     * instance rather than in the application cache: a cached result outlives
     * the run that read it, so an empty list read before the table existed (or
     * a schema the legacy owner has since changed) would silently downgrade
     * every later run to unordered offset chunking.
     *
     * @var array<string, array<string, array<int, array<string, mixed>>>>
     */
    protected array $schemaMemo = [];

    /**
     * Why an inspection failed, keyed by kind then table, so the error that
     * stops the run can say what went wrong (a permission, a bad connection)
     * instead of only pointing at the log.
     *
     * @var array<string, array<string, \Throwable>>
     */
    protected array $schemaFailures = [];

    public function __construct(
        protected string $job_class,
        protected string $conn,
        protected string $table,
        protected Expression $table_expr,
        protected array $wheres,
        protected array $joins,
        protected int $chunk_size = 500,
        protected bool $sync = false,
        protected array $columns = [],
    ) {
        $this->chunk_size = max(1, $this->chunk_size);

        // Fail on a bad alias_case here, in the command, rather than once per
        // chunk when handle() builds the select.
        $this->identifiers()->aliasCase();

        // Before any count or boundary query, so a typo or a table that has
        // not been restored yet is a command error rather than a raw
        // QueryException.
        $this->assertTablesExist();

        $this->primaryKeyColumns = $this->resolvePrimaryKeyColumns();
        $this->keyColumn = $this->resolveKeyColumn();

        $this->assertSelectedColumnsExist();
        $this->assertAliasesAreUnique();

        // Here rather than when the first chunk query is shipped, so a bound
        // constraint is a command error on the offset path too, which ships
        // no SQL until handle().
        $this->assertConstraintsAreUnbound();

        // Nothing stable to order or split by: one chunk job reads the whole
        // table, so every row is processed exactly once.
        $this->singleChunk = $this->primaryKeyColumns === [];

        // Keyset chunking gets its totals from the boundary query, which walks
        // the key column once and reports both the boundaries and the distinct
        // key count. Only the offset fallback needs a separate count.
        if ($this->keyColumn === null) {
            $count_query = DB::connection($this->conn)->table($this->table_expr);

            $this->applyConstraints($count_query);

            $this->totalCount = $count_query->count();
            $this->jobCount = match (true) {
                $this->totalCount === 0 => 0,
                $this->singleChunk => 1,
                default => (int) ceil($this->totalCount / $this->chunk_size),
            };

            return;
        }

        $this->boundaries = $this->computeChunkBoundaries();
        $this->jobCount = count($this->boundaries);
    }

    /**
     * @param  \Closure|null  $onChunk  Called after each chunk is dispatched or,
     *                                  in sync mode, after it has run. Lets the
     *                                  command report progress for work that
     *                                  never reaches a queue to be counted.
     */
    public function handle(?\Closure $onChunk = null): void
    {
        // ⚙️ Precompute aliased columns once per job
        $selectColumns = $this->getPrefixedColumns();

        $this->dispatchChunks(
            $this->keyColumn === null
                ? $this->offsetChunkQueries($selectColumns)
                : $this->keysetChunkQueries($selectColumns),
            $onChunk
        );
    }

    /**
     * The chunk queries for a table with a usable key column.
     *
     * A generator so that a table split into tens of thousands of chunks never
     * holds every query builder in memory at once.
     *
     * @return \Generator<int, Builder>
     */
    protected function keysetChunkQueries(array $selectColumns): \Generator
    {
        $qualifiedKey = $this->qualifyKeyColumn($this->keyColumn);

        foreach ($this->boundaries ?? [] as [$lowerBound, $upperBound]) {
            $query = DB::connection($this->conn)
                ->table($this->table_expr)
                ->select($selectColumns);

            $this->applyConstraints($query);

            // Raw predicates with cast integers. dispatchChunks() ships
            // $query->toSql(), which discards bindings entirely, so a bound
            // where() would silently lose its value.
            $query->whereRaw($qualifiedKey.' >= '.(int) $lowerBound);

            if ($upperBound !== null) {
                $query->whereRaw($qualifiedKey.' < '.(int) $upperBound);
            }

            // orderByRaw, not orderBy, so the grammar does not re-split the
            // already quoted qualified identifier on its dots, which would
            // break a MySQL table name that contains one.
            $query->orderByRaw($qualifiedKey.' asc');

            yield $query;
        }
    }

    /**
     * Fallback for tables without a single column integer primary key.
     *
     * Offset chunking is retained, but ordered by the primary key so that the
     * sequence of rows is stable across the separate per chunk queries. A
     * table with no primary key and no non-null unique index has nothing
     * deterministic to order by, so it yields one query for the whole table:
     * no skip, no take (a take of chunk_size would silently drop the rest) and
     * no ORDER BY.
     */
    protected function offsetChunkQueries(array $selectColumns): \Generator
    {
        if ($this->singleChunk) {
            if ($this->jobCount === 0) {
                return;
            }

            $query = DB::connection($this->conn)
                ->table($this->table_expr)
                ->select($selectColumns);

            $this->applyConstraints($query);

            yield $query;

            return;
        }

        $orderBy = $this->getFallbackOrderBy();

        for ($i = 0; $i < $this->jobCount; $i++) {
            $offset = $i * $this->chunk_size;

            $query = DB::connection($this->conn)
                ->table($this->table_expr)
                ->skip($offset)
                ->take($this->chunk_size)
                ->select($selectColumns);

            $this->applyConstraints($query);

            if ($orderBy !== null) {
                $query->orderByRaw($orderBy);
            }

            yield $query;
        }
    }

    /**
     * Push the chunk jobs onto the queue.
     *
     * Queued jobs go out through the driver's bulk API, which is one multi-row
     * insert for the database driver and one pipelined transaction for Redis,
     * rather than a round trip per chunk. Pushes are capped at
     * DISPATCH_BATCH_SIZE so a table split into tens of thousands of chunks
     * does not build one enormous statement.
     *
     * @param  iterable<Builder>  $queries
     */
    protected function dispatchChunks(iterable $queries, ?\Closure $onChunk = null): void
    {
        $pending = [];

        foreach ($queries as $query) {
            $migration_job = (new $this->job_class)
                ->setQuery($this->shippableSql($query))
                ->setConnection($this->conn)
                ->setTable($this->table);

            if ($this->sync) {
                dispatch_sync($migration_job);

                if ($onChunk !== null) {
                    $onChunk();
                }

                continue;
            }

            $pending[] = $migration_job;

            if (count($pending) >= self::DISPATCH_BATCH_SIZE) {
                $this->pushChunks($pending, $onChunk);
                $pending = [];
            }
        }

        if ($pending !== []) {
            $this->pushChunks($pending, $onChunk);
        }
    }

    /**
     * Refuse constraints that carry bindings before any chunk is planned.
     *
     * No configuration produces one: wheres are applied with whereRaw() and
     * joins compare columns. This guards against a future change, or a
     * subclass overriding applyConstraints(), that adds a bound value.
     *
     * @throws \InvalidArgumentException
     */
    protected function assertConstraintsAreUnbound(): void
    {
        $query = DB::connection($this->conn)->table($this->table_expr);

        $this->applyConstraints($query);

        $this->shippableSql($query);
    }

    /**
     * The query's SQL, for statements that are sent without bindings.
     *
     * Both the chunk queries and the boundary query are shipped as bare SQL,
     * so a bound value would be dropped and the query would silently match the
     * wrong rows (on the boundary query, usually none, giving zero chunks).
     * Constraints must be raw predicates with the values inlined.
     *
     * InvalidArgumentException rather than LogicException because the
     * command's makeSpawner() reports that one as a clean error.
     *
     * @throws \InvalidArgumentException
     */
    protected function shippableSql(Builder $query): string
    {
        if ($query->getBindings() !== []) {
            throw new \InvalidArgumentException(
                'Queries are shipped as SQL without their bindings, so a bound value would be silently lost. '
                .'Express constraints as raw predicates with the values inlined.'
            );
        }

        return $query->toSql();
    }

    /**
     * @param  array<int, object>  $jobs
     */
    protected function pushChunks(array $jobs, ?\Closure $onChunk = null): void
    {
        Queue::connection(config('laravel-migration.queue_connection'))
            ->bulk($jobs, '', config('laravel-migration.queue_name'));

        if ($onChunk === null) {
            return;
        }

        foreach ($jobs as $ignored) {
            $onChunk();
        }
    }

    /**
     * Compute the keyset chunk boundaries in a single indexed pass over the
     * key column.
     *
     * When the table is joined, the innermost query selects DISTINCT keys
     * rather than joined rows. A one to many join fans out rows, and numbering
     * the joined rows would let a boundary land mid key, so both adjacent
     * range chunks would match that key. Numbering distinct keys makes every
     * boundary key aligned, and each source key therefore falls in exactly one
     * chunk. The trade off is that a fanning join can produce a chunk carrying
     * more than chunk_size rows.
     *
     * An unjoined table cannot repeat its key, so it skips the dedup pass.
     *
     * The same pass also reports the total number of distinct keys via
     * COUNT(*) OVER (), so totalCount costs nothing beyond this query.
     *
     * @return array<int, array{0: int, 1: int|null}> [lowerBound, upperBound]
     *                                                pairs. The final upper
     *                                                bound is null, leaving
     *                                                the last chunk open ended.
     */
    protected function computeChunkBoundaries(): array
    {
        $qualifiedKey = $this->qualifyKeyColumn($this->keyColumn);

        $keys = DB::connection($this->conn)
            ->table($this->table_expr)
            ->select(new Expression($qualifiedKey.' as chunk_key'));

        // Only a join can repeat the key. Without one the key column is unique
        // by definition, and DISTINCT just adds a dedup pass over it.
        if ($this->joins !== []) {
            $keys->distinct();
        }

        $this->applyConstraints($keys);

        // Two nested subqueries rather than GROUP BY plus a window in one
        // level, which avoids any question about window versus group by
        // evaluation order across engines.
        $sql = sprintf(
            'select chunk_key, total_keys from ('
                .'select chunk_key,'
                .' row_number() over (order by chunk_key) as row_num,'
                .' count(*) over () as total_keys'
                .' from (%s) as source_keys'
            .') as ordered_keys where (row_num - 1) %% %d = 0 order by row_num',
            $this->shippableSql($keys),
            $this->chunk_size
        );

        $rows = DB::connection($this->conn)->select($sql);

        $this->totalCount = $rows === [] ? 0 : (int) $rows[0]->total_keys;

        $keys = array_map(static fn (object $row): int => (int) $row->chunk_key, $rows);

        $boundaries = [];

        foreach ($keys as $index => $key) {
            $boundaries[] = [$key, $keys[$index + 1] ?? null];
        }

        return $boundaries;
    }

    /**
     * Resolve the column to chunk on. Keyset chunking only engages for a
     * single column integer primary key on an engine with window functions,
     * and never with a right or full join: those return right-side rows that
     * match no base row, whose base key is NULL. `key >= lower` is never true
     * for NULL, so keyset chunks would skip them, and the boundary query
     * would count the NULL as a key. The offset fallback reads them.
     */
    protected function resolveKeyColumn(): ?string
    {
        if (count($this->primaryKeyColumns) !== 1) {
            return null;
        }

        if ($this->hasRightOrFullJoin()) {
            return null;
        }

        if (! $this->supportsWindowFunctions()) {
            return null;
        }

        $column = $this->primaryKeyColumns[0];

        $type = collect($this->sourceColumns($this->table))
            ->firstWhere('name', $column)['type_name'] ?? null;

        return in_array($type, self::INTEGER_TYPES, true) ? $column : null;
    }

    /**
     * Whether any configured join keeps unmatched right-side rows. The type is
     * matched on its prefix so `right outer` and `full outer` count too, and
     * defaults to inner as applyConstraints() does.
     */
    protected function hasRightOrFullJoin(): bool
    {
        return collect($this->joins)->contains(function (array $join): bool {
            $type = strtolower(trim($join['type'] ?? 'inner'));

            return str_starts_with($type, 'right') || str_starts_with($type, 'full');
        });
    }

    /**
     * The source table's columns, read once per table per spawner instance.
     *
     * The constructor needs column types to pick a key column and handle()
     * needs column names to build the select, so both go through here rather
     * than issuing their own schema queries.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function sourceColumns(string $table): array
    {
        return $this->rememberSchema($table, 'columns', fn (): array => $this->identifiers()->splitsQualifiedNames()
            ? DB::connection($this->conn)->getSchemaBuilder()->getColumns($table)
            : $this->readLiteralSchema($table, 'columns'));
    }

    /**
     * The source table's indexes, read once per table per spawner instance.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function sourceIndexes(string $table): array
    {
        return $this->rememberSchema($table, 'indexes', fn (): array => $this->identifiers()->splitsQualifiedNames()
            ? DB::connection($this->conn)->getSchemaBuilder()->getIndexes($table)
            : $this->readLiteralSchema($table, 'indexes'));
    }

    /**
     * Read columns or indexes on a driver where a dot is part of the table
     * name (MySQL, MariaDB), looking the whole name up in the connection's
     * own database.
     *
     * From Laravel 12 the schema builder splits every name on its dot, on
     * these drivers too, so a legacy table literally named LEGACY.USERS was
     * looked up as table USERS in database LEGACY and came back empty. The
     * grammar's compile methods take the database and table as separate
     * arguments on Laravel 11, 12 and 13 alike, so calling them directly
     * keeps the name whole on every supported version.
     *
     * @param  'columns'|'indexes'  $kind
     * @return array<int, array<string, mixed>>
     */
    protected function readLiteralSchema(string $table, string $kind): array
    {
        $connection = DB::connection($this->conn);

        // Resolving the builder also installs the default schema grammar,
        // which a connection does not have until something asks for it.
        $connection->getSchemaBuilder();

        $grammar = $connection->getSchemaGrammar();
        $database = $connection->getDatabaseName();
        $table = $connection->getTablePrefix().$table;
        $processor = $connection->getPostProcessor();

        return $kind === 'columns'
            ? $processor->processColumns($connection->selectFromWriteConnection($grammar->compileColumns($database, $table)))
            : $processor->processIndexes($connection->selectFromWriteConnection($grammar->compileIndexes($database, $table)));
    }

    /**
     * Read one piece of schema for a source table, at most once per kind per
     * table for the life of this instance.
     *
     * A failed inspection is memoised as empty too, so it is logged once
     * rather than once per caller.
     *
     * @param  \Closure(): array<int, array<string, mixed>>  $callback
     * @return array<int, array<string, mixed>>
     */
    protected function rememberSchema(string $table, string $kind, \Closure $callback): array
    {
        if (isset($this->schemaMemo[$kind]) && array_key_exists($table, $this->schemaMemo[$kind])) {
            return $this->schemaMemo[$kind][$table];
        }

        try {
            $schema = $callback();
        } catch (\Throwable $e) {
            $this->warn("could not inspect {$kind}", $e);

            $this->schemaFailures[$kind][$table] = $e;
            $schema = [];
        }

        return $this->schemaMemo[$kind][$table] = $schema;
    }

    /**
     * Fail when the base table or a joined table cannot be seen on the source
     * connection.
     *
     * Schema::hasTable() is avoided because on MySQL it resolves a dotted
     * name differently from SourceIdentifiers. A table with no columns is
     * indistinguishable from a missing one through the schema builder, and
     * neither can be migrated.
     */
    protected function assertTablesExist(): void
    {
        foreach (array_unique($this->selectableTables()) as $table) {
            if ($this->sourceColumns($table) === []) {
                $cause = $this->schemaFailures['columns'][$table] ?? null;

                throw new \InvalidArgumentException(sprintf(
                    'Table "%s" was not found on connection "%s", has no columns, or could not be inspected (see the log).%s',
                    $table,
                    $this->conn,
                    $cause === null ? '' : ' Inspection failed: '.$cause->getMessage()
                ));
            }
        }
    }

    /**
     * The columns that identify a row of the base table: its primary key or,
     * when it has none, its narrowest unique index whose columns are all NOT
     * NULL. The rest of the spawner treats the result exactly as a primary key
     * (keyset eligibility, offset ORDER BY, the projection always including it).
     *
     * A nullable unique index is not a key: most engines allow several NULLs
     * in one, so it cannot order rows deterministically. Of the qualifying
     * indexes the one with the fewest columns wins, the first returned on a tie.
     *
     * Known limitation: PostgreSQL reports a partial unique index like a full
     * one, so one that only covers some rows can be picked although it is not
     * a true key. Laravel's PostgreSQL and MySQL index readers also drop
     * expression parts, so UNIQUE (TENANT_ID, lower(EMAIL)) is reported as
     * the columns [TENANT_ID] and can be chosen as a key it is not.
     *
     * @return array<int, string> Empty when the table has no usable key.
     */
    protected function resolvePrimaryKeyColumns(): array
    {
        $indexes = $this->sourceIndexes($this->table);

        // Not a key-less table: an unreadable index list would otherwise run
        // a keyed table as one job and log that it has no primary key.
        if (isset($this->schemaFailures['indexes'][$this->table])) {
            throw new \InvalidArgumentException(sprintf(
                'Table "%s" on connection "%s" could not have its indexes read (see the log). Inspection failed: %s',
                $this->table,
                $this->conn,
                $this->schemaFailures['indexes'][$this->table]->getMessage()
            ));
        }

        $primary = collect($indexes)
            ->first(fn (array $index): bool => ($index['primary'] ?? false) === true);

        if ($primary !== null) {
            return array_values($primary['columns']);
        }

        $nullable = collect($this->sourceColumns($this->table))
            ->mapWithKeys(fn (array $column): array => [$column['name'] => ($column['nullable'] ?? true) !== false]);

        $unique = collect($indexes)
            ->filter(fn (array $index): bool => ($index['unique'] ?? false) === true
                && ($index['columns'] ?? []) !== []
                && collect($index['columns'])->every(fn (string $column): bool => $nullable->get($column, true) === false))
            ->values()
            // sortBy is stable, so equal widths keep getIndexes() order.
            ->sortBy(fn (array $index): int => count($index['columns']))
            ->first();

        if ($unique !== null) {
            $this->warn(sprintf(
                'has no primary key, so its chunks are ordered by unique index %s (%s)',
                $unique['name'] ?? '(unnamed)',
                implode(', ', $unique['columns'])
            ));

            return array_values($unique['columns']);
        }

        $this->warn('has no primary key or non-null unique index, so it runs as one chunk job: its rows cannot be split across jobs without being processed twice or skipped. Add a primary key or unique index to the source table to split it');

        return [];
    }

    /**
     * The chunk boundary query uses ROW_NUMBER() and COUNT(*) OVER (), which
     * need MySQL 8.0+, MariaDB 10.2+ or SQLite 3.25+. PostgreSQL and SQL
     * Server have had window functions for longer than Laravel has supported
     * them. Any other driver falls back to offset chunking, which is still
     * ordered and deterministic, rather than gambling on the boundary SQL.
     */
    protected function supportsWindowFunctions(): bool
    {
        $connection = DB::connection($this->conn);

        $minimum = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => null,
            'sqlite' => '3.25',
            'pgsql', 'sqlsrv' => true,
            default => false,
        };

        if (is_bool($minimum)) {
            return $minimum;
        }

        try {
            $version = (string) $connection->getServerVersion();
        } catch (\Throwable $e) {
            $this->warn('could not determine the server version', $e);

            return false;
        }

        // MariaDB reports either "10.11.2-MariaDB" or, behind the legacy
        // replication handshake, "5.5.5-10.11.2-MariaDB", under either the
        // mysql or the mariadb driver.
        if ($minimum === null) {
            $isMariaDb = $connection->getDriverName() === 'mariadb'
                || str_contains(strtolower($version), 'mariadb');
            $version = preg_replace('/^5\.5\.5-/', '', $version);
            $minimum = $isMariaDb ? '10.2' : '8.0';
        }

        if (! preg_match('/^\d+\.\d+(\.\d+)?/', $version, $matches)) {
            return false;
        }

        return version_compare($matches[0], $minimum, '>=');
    }

    /**
     * Qualify a column against the base table.
     */
    protected function qualifyKeyColumn(string $column): string
    {
        return $this->qualifyColumn($this->table, $column);
    }

    /**
     * Qualify a column against a table, quoted by the source connection's
     * grammar. See SourceIdentifiers for how a dot in the table name is read.
     */
    protected function qualifyColumn(string $table, string $column): string
    {
        return $this->identifiers()->column($table, $column);
    }

    /**
     * Built on demand rather than held, so the grammar always follows the
     * source connection as it is at call time.
     */
    protected function identifiers(): SourceIdentifiers
    {
        return SourceIdentifiers::for($this->conn);
    }

    /**
     * The offset fallback's ORDER BY: the base key, then each joined table's
     * primary key in join order.
     *
     * With a one-to-many join, the joined rows that share a base key have no
     * fixed order unless the joined table's key breaks the tie, so separate
     * OFFSET queries could split them differently across a chunk boundary and
     * repeat or drop rows. Only a joined table's primary index is used, not
     * the unique-index fallback of the base table; one without a primary key
     * adds nothing and is warned about. Read here, not in the constructor, so
     * a keyset run never inspects the joined tables' indexes.
     *
     * Null when the base table has no key, since that run is one unordered
     * chunk.
     */
    protected function getFallbackOrderBy(): ?string
    {
        if ($this->primaryKeyColumns === []) {
            return null;
        }

        $columns = collect($this->primaryKeyColumns)
            ->map(fn (string $column): string => $this->qualifyKeyColumn($column));

        foreach (array_unique(array_column($this->joins, 'table')) as $joinTable) {
            $primary = collect($this->sourceIndexes($joinTable))
                ->first(fn (array $index): bool => ($index['primary'] ?? false) === true);

            if ($primary === null) {
                $this->warn(sprintf(
                    'is joined to table "%s", which has no primary key, so rows from it that share a base key are not ordered deterministically and may be processed twice or skipped',
                    $joinTable
                ));

                continue;
            }

            foreach ($primary['columns'] as $column) {
                $columns->push($this->qualifyColumn($joinTable, $column));
            }
        }

        return $columns->map(fn (string $column): string => $column.' asc')->implode(', ');
    }

    /**
     * Apply the configured wheres and joins to a query.
     */
    protected function applyConstraints(Builder $query): void
    {
        foreach ($this->wheres as $where) {
            $query->whereRaw($where);
        }

        // Only table, first and second are required; the config documents
        // operator and type as optional.
        foreach ($this->joins as $join) {
            $query->join(
                $join['table'],
                $join['first'],
                $join['operator'] ?? '=',
                $join['second'],
                $join['type'] ?? 'inner'
            );
        }
    }

    protected function warn(string $message, ?\Throwable $e = null): void
    {
        Log::warning(sprintf(
            'laravel-migration: table "%s" on connection "%s" %s.%s',
            $this->table,
            $this->conn,
            $message,
            $e === null ? '' : ' '.$e->getMessage()
        ));
    }

    /**
     * Build the chunk query's select list, each column aliased with the
     * initials of its table name so that same-named columns on joined tables
     * do not collide (USERS.FNAME becomes U_FNAME).
     *
     * Aliases are quoted, so the case built here is the case the job sees on
     * every driver. On PostgreSQL that is upper case by default, so a legacy
     * schema whose names were folded to lower case still yields U_FNAME. See
     * the alias_case config key.
     *
     * Returned as expressions because the identifiers are already quoted; a
     * plain string would be re-split on its dots by the grammar.
     *
     * @return array<int, Expression>
     */
    protected function getPrefixedColumns(): array
    {
        $identifiers = $this->identifiers();
        $columns = [];

        foreach ($this->selectedColumns() as [$table, $column]) {
            $columns[] = new Expression(sprintf(
                '%s as %s',
                $identifiers->column($table, $column),
                $identifiers->alias($this->columnAlias($table, $column))
            ));
        }

        return $columns;
    }

    /**
     * The alias a column is selected under, before quoting. The one place it
     * is built, so the select list and the collision check cannot drift apart.
     */
    protected function columnAlias(string $table, string $column): string
    {
        return $this->identifiers()->caseAlias($this->aliasPrefix($table).'_'.$column);
    }

    /**
     * Refuse a select in which two columns share an alias.
     *
     * Aliases are only table initials plus the column name, so USERS.NAME and
     * UNITS.NAME are both U_NAME, and the select would carry both while
     * $item->U_NAME silently held whichever value the driver kept. PostgreSQL
     * also truncates identifiers to 63 bytes, which makes two long aliases
     * that differ only after that point collide the same way. Checked here, in
     * the command, so nothing is dispatched.
     */
    protected function assertAliasesAreUnique(): void
    {
        $driver = DB::connection($this->conn)->getDriverName();
        $groups = [];

        foreach ($this->selectedColumns() as [$table, $column]) {
            $alias = $this->columnAlias($table, $column);
            $groups[$this->aliasComparisonKey($driver, $alias)][] = ["{$table}.{$column}", $alias];
        }

        $collisions = [];
        $keyCollisions = [];
        $otherCollisions = 0;

        foreach ($groups as $key => $members) {
            if (count($members) < 2) {
                continue;
            }

            $names = array_column($members, 0);
            $last = array_pop($names);
            $list = ($names === [] ? '' : implode(', ', $names).' and ').$last;

            $truncated = count(array_unique(array_column($members, 1))) > 1;

            // The base key is selected whatever the "columns" setting says,
            // so for these groups that setting cannot be the way out.
            $baseKeys = array_values(array_intersect(
                array_column($members, 0),
                array_map(fn (string $column): string => "{$this->table}.{$column}", $this->primaryKeyColumns)
            ));

            if ($baseKeys === []) {
                $otherCollisions++;
            } else {
                $keyCollisions = array_merge($keyCollisions, $baseKeys);
            }

            $collisions[] = $truncated
                ? sprintf('%s collide after PostgreSQL truncates their aliases to 63 bytes (%s)', $list, $key)
                : sprintf('%s as %s', $list, $key);
        }

        if ($collisions !== []) {
            $advice = [];

            if ($otherCollisions > 0) {
                $advice[] = 'Use the table\'s "columns" setting to select only one of each pair.';
            }

            if ($keyCollisions !== []) {
                $advice[] = sprintf(
                    '%s %s always selected, so the "columns" setting cannot remove %s; leave the other table\'s column out of "columns" if the job does not need it, or expose it under a different name through a source view.',
                    implode(', ', array_unique($keyCollisions)),
                    count(array_unique($keyCollisions)) === 1 ? 'is' : 'are',
                    count(array_unique($keyCollisions)) === 1 ? 'it' : 'them'
                );
            }

            throw new \InvalidArgumentException(sprintf(
                'Table "%s" selects columns that share an alias, so one value would silently overwrite the other: %s. %s',
                $this->table,
                implode('; ', $collisions),
                implode(' ', $advice)
            ));
        }
    }

    /**
     * What two aliases are compared by. PostgreSQL keeps only the first 63
     * bytes of an identifier; every other driver keeps the whole alias, and
     * compares it case-sensitively because aliases are always quoted.
     */
    protected function aliasComparisonKey(string $driver, string $alias): string
    {
        return $driver === 'pgsql' ? substr($alias, 0, 63) : $alias;
    }

    /**
     * The [table, column] pairs the chunk query selects.
     *
     * With no configured projection this is every column of every table
     * involved, which is what the package has always done. A configured
     * projection narrows it to the listed columns plus the base table's
     * primary key, which the chunk query orders by and which migration jobs
     * almost always need.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    protected function selectedColumns(): array
    {
        if ($this->columns === []) {
            $all = [];

            foreach ($this->selectableTables() as $table) {
                foreach (array_column($this->sourceColumns($table), 'name') as $column) {
                    $all[] = [$table, $column];
                }
            }

            return $all;
        }

        $selected = [];

        foreach ($this->primaryKeyColumns as $column) {
            $selected["{$this->table}.{$column}"] = [$this->table, $column];
        }

        foreach ($this->columns as $specification) {
            [$table, $column] = $this->resolveColumn($specification);
            $selected["{$table}.{$column}"] = [$table, $column];
        }

        return array_values($selected);
    }

    /**
     * Fail at dispatch time, in the command, rather than once per chunk job on
     * a worker where the only symptom is a column-not-found SQL error.
     */
    protected function assertSelectedColumnsExist(): void
    {
        $unknown = [];

        foreach ($this->columns as $specification) {
            [$table, $column] = $this->resolveColumn($specification);

            if (! in_array($column, array_column($this->sourceColumns($table), 'name'), true)) {
                $unknown[] = $specification;
            }
        }

        if ($unknown !== []) {
            throw new \InvalidArgumentException(sprintf(
                'Table "%s" is configured to migrate columns that do not exist on connection "%s": %s.',
                $this->table,
                $this->conn,
                implode(', ', $unknown)
            ));
        }
    }

    /**
     * Split a configured column into its table and column.
     *
     * Table names may themselves contain a dot, so the known table names are
     * matched longest-first rather than splitting on the first dot. An
     * unqualified name belongs to the base table.
     *
     * @return array{0: string, 1: string}
     */
    protected function resolveColumn(string $specification): array
    {
        $tables = $this->selectableTables();

        usort($tables, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($tables as $table) {
            if (str_starts_with($specification, $table.'.')) {
                return [$table, substr($specification, strlen($table) + 1)];
            }
        }

        return [$this->table, $specification];
    }

    /**
     * The base table plus every joined table.
     *
     * @return array<int, string>
     */
    protected function selectableTables(): array
    {
        return array_merge([$this->table], array_column($this->joins, 'table'));
    }

    /**
     * The alias prefix for a table: the initials of its underscore-separated
     * parts, so USER_COMPANY becomes U_C. A schema qualifier is not part of
     * it, so legacy.user_account becomes u_a on PostgreSQL.
     */
    protected function aliasPrefix(string $table): string
    {
        return collect(explode('_', $this->identifiers()->baseName($table)))
            ->map(fn (string $part): string => substr($part, 0, 1))
            ->implode('_');
    }
}
