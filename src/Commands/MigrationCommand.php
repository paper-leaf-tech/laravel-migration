<?php

namespace PaperleafTech\LaravelMigration\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PaperleafTech\LaravelMigration\Jobs\BaseMigrationJob;
use PaperleafTech\LaravelMigration\Jobs\MigrationJobSpawner;
use PaperleafTech\LaravelMigration\Support\SourceIdentifiers;
use Symfony\Component\Console\Helper\ProgressBar;

class MigrationCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * Example for running on local:
     *
     * php artisan migration:run --all
     * php artisan migration:run TABLENAME
     *
     * @var string
     */
    protected $signature = 'migration:run 
        {table? : Migrate a single table see config/laravel-migration.php table_job_mapping}
        {--A|all : Migrate all tables}
        {--group= : Group index (start from 0) to start the migrate all tables on}
        {--chunk-size= : Override the configured chunk size for this run}
        {--queue : Push a single table onto the queue instead of running it in this process}
        {--sync : Run every table in this process, with no queue worker}
        {--no-wait : Dispatch the jobs and exit without waiting for the queue to drain}
        {--dry-run : Report what would be dispatched without dispatching anything}';

    protected $queueName;

    protected $queueConnection;

    protected $connection;

    protected $chunkSize;

    protected $mapping;

    protected $dependencyMapping;

    protected $afterJobs;

    /**
     * Run everything in this process rather than on the queue.
     */
    protected bool $runSynchronously = false;

    /**
     * Dispatch and return without waiting for the queue to drain.
     */
    protected bool $skipWaiting = false;

    /**
     * Report what would be dispatched without dispatching it.
     */
    protected bool $dryRun = false;

    /**
     * Whether this run migrates every table (--all), the only kind of run
     * that dispatches after jobs. True until handle() reads the options, so
     * a caller verifying the environment directly gets every check.
     */
    protected bool $migratingAll = true;

    /**
     * Whether this run will wait on the queue, and so count failed jobs.
     * True until handle() reads the options, for the same reason.
     */
    protected bool $waitsOnQueue = true;

    /**
     * Collected [table, rows, jobs] rows for the dry-run report.
     *
     * @var array<int, array{0: string, 1: int, 2: int}>
     */
    protected array $plan = [];

    /**
     * When the run started, for the closing summary.
     */
    protected ?float $startedAt = null;

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Migrates the old database records into the new database.';

    /**
     * The queue drivers getQueueCount() knows how to poll. A queue connection
     * is judged by its configured driver, not by what it is called: a
     * connection named "migrations" can be a redis queue, and one named
     * "redis" can be anything.
     */
    protected const SUPPORTED_QUEUE_DRIVERS = ['database', 'redis'];

    /**
     * How long the queue depth may stay unchanged before the wait warns that
     * nothing appears to be consuming it.
     */
    protected const STALL_WARNING_SECONDS = 300;

    /**
     * Longest gap between queue polls. The wait backs off towards this while
     * the queue is not moving and drops back to one second as soon as it is,
     * so a migration that runs for hours does not spend it counting rows.
     */
    protected const MAX_POLL_SECONDS = 10;

    public function __construct()
    {
        parent::__construct();

        // Also loaded here so a command driven without handle() (verifying
        // the environment, or waiting on a queue, from a test or another
        // caller) starts out configured.
        $this->loadConfiguration();
    }

    /**
     * Read the package configuration into the command.
     *
     * handle() calls this on every run: Artisan resolves a command once and
     * reuses the instance, so configuration read only at construction would
     * miss any change made after the first run in the same process.
     *
     * Because of that, a subclass that sets any of these properties in its
     * constructor has them overwritten on every run. To change them, override
     * this method, call parent::loadConfiguration(), then adjust.
     */
    protected function loadConfiguration(): void
    {
        $this->queueName = config('laravel-migration.queue_name');
        $this->queueConnection = config('laravel-migration.queue_connection');
        $this->connection = config('laravel-migration.database_connection');
        $this->chunkSize = config('laravel-migration.default_chunk_size');
        $this->mapping = config('laravel-migration.table_job_mapping');
        $this->dependencyMapping = config('laravel-migration.table_dependency_groups');
        $this->afterJobs = config('laravel-migration.after_jobs', []);
    }

    public function verifyEnvironment(): bool
    {
        // Check if the migration connection is set, and valid.
        $connection = config('database.connections.'.$this->connection);
        if (! $connection) {
            $this->error('The migration source and destination are not set or valid in your config/laravel-migration.php file.');

            return false;
        }

        $driver = $this->queueDriver();

        if (! in_array($driver, self::SUPPORTED_QUEUE_DRIVERS, true)) {
            $this->error(sprintf(
                'Unsupported queue connection "%s" (driver "%s"). laravel-migration can only track progress on a %s queue.',
                $this->queueConnection,
                $driver ?? 'not configured',
                implode(' or ', self::SUPPORTED_QUEUE_DRIVERS)
            ));

            return false;
        }

        if ($driver === 'database' && ! Schema::connection($this->queueDatabase())->hasTable($this->queueTable())) {
            $this->error(sprintf(
                'The queue table "%s" is not present on the "%s" database connection. Install it before running a migration.',
                $this->queueTable(),
                $this->queueDatabase() ?? config('database.default')
            ));

            return false;
        }

        if ($driver === 'redis' && ! $this->redisIsReachable($cause)) {
            $this->error($cause === null
                ? 'Redis server is not reachable or not running.'
                : 'Redis server is not reachable or not running: '.$cause->getMessage());

            return false;
        }

        // Counting failures happens mid-run, after chunks are dispatched, and
        // only while waiting on the queue. A broken failed-jobs connection is
        // cheaper to find out about now, but a run that never waits never
        // reads it and should not be stopped by it.
        if ($this->waitsOnQueue) {
            try {
                $this->failedJobCount();
            } catch (\Throwable $e) {
                $this->error(sprintf(
                    'Failed jobs cannot be read from the "%s" database connection (queue.failed.database): %s',
                    config('queue.failed.database') ?? config('database.default'),
                    $e->getMessage()
                ));

                return false;
            }
        }

        // Check that mapping classes exist.
        foreach ($this->mapping as $table => $job) {
            $class = is_array($job) ? ($job['job'] ?? null) : $job;

            if (! is_string($class) || ! class_exists($class)) {
                $this->error("The migration job for table '{$table}' is not a valid class.");

                return false;
            }

            // The spawner and the chunk pipeline call BaseMigrationJob's
            // methods, so a class that merely has a handleItem() method would
            // fail on the first chunk, hours into a run, not here.
            if (! is_subclass_of($class, BaseMigrationJob::class)) {
                $this->error("The migration job for table '{$table}' ({$class}) must extend ".BaseMigrationJob::class.'.');

                return false;
            }
        }

        // An after job that does not exist would otherwise be skipped without
        // a word, after every table has already been migrated. Only --all
        // runs after jobs, so a single-table run does not check them.
        foreach ($this->migratingAll ? (array) $this->afterJobs : [] as $job) {
            if (! is_string($job) || ! class_exists($job)) {
                $this->error(sprintf('The after job "%s" is not a valid class.', is_string($job) ? $job : get_debug_type($job)));

                return false;
            }
        }

        return true;
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // No time limit for this command.
        set_time_limit(0);

        // Before the chunk size override, which replaces the configured value.
        $this->loadConfiguration();

        if (! $this->applyChunkSizeOverride()) {
            return Command::FAILURE;
        }

        // Artisan resolves a command once and reuses it, so per-run state has
        // to be cleared rather than assumed fresh. Read before verifying the
        // environment, which checks only what this kind of run will use.
        $this->plan = [];
        $this->startedAt = microtime(true);
        $this->runSynchronously = (bool) $this->option('sync');
        $this->skipWaiting = (bool) $this->option('no-wait');
        $this->dryRun = (bool) $this->option('dry-run');

        $opts = $this->options();
        $args = $this->arguments();

        $table = Arr::get($args, 'table', null);
        $all = (bool) Arr::get($opts, 'all', false);
        $group = (int) Arr::get($opts, 'group', 0);

        // A table argument wins over --all, as the dispatch below does. A
        // single table runs in process unless --queue, and --sync keeps a
        // --queue run in process too (see migrateTable()).
        $this->migratingAll = empty($table);
        $this->waitsOnQueue = ! $this->dryRun && $this->shouldWait(
            $this->migratingAll ? null : ! $this->option('queue') || $this->runSynchronously
        );

        if (! $this->verifyEnvironment()) {
            return Command::FAILURE;
        }

        if ($table === null && $all === false) {
            $this->error('Specify a table or choose to migrate all tables.');

            return Command::FAILURE;
        }

        if (! $this->checkForLogging()) {
            return Command::FAILURE;
        }

        // Migrate a single table. Synchronous unless --queue is given, which
        // keeps the historical behaviour of `migration:run TABLE`.
        if (! empty($table)) {
            $succeeded = $this->migrateTable($table, sync: ! $this->option('queue'));
        }
        // Migrate all tables.
        else {
            $succeeded = $this->migrateAllTables($group);
        }

        return $succeeded ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Apply --chunk-size, which overrides both the configured default and any
     * per-table chunk size for this run.
     */
    protected function applyChunkSizeOverride(): bool
    {
        $override = $this->option('chunk-size');

        if ($override === null) {
            return true;
        }

        if (! ctype_digit((string) $override) || (int) $override < 1) {
            $this->error('The chunk size must be a positive integer.');

            return false;
        }

        $this->chunkSize = (int) $override;

        return true;
    }

    public function checkForLogging(): bool
    {
        if (! class_exists('Laravel\Telescope\TelescopeServiceProvider')) {
            return true;
        }

        $telescope_paused = Cache::get('telescope:pause-recording');
        if ($telescope_paused !== true) {
            Cache::set('telescope:pause-recording', true);
            $this->warn('Telescope recording has been paused to avoid logging migration queries.');
        }

        return true;
    }

    /**
     * @param  bool|null  $sync  Run the group's chunks in this process. Null
     *                           follows --sync; a single table passes true
     *                           because it runs in process unless --queue.
     * @return bool Whether every table in the group was dispatched.
     */
    public function migrateJobGroup(array $group, ProgressBar $progressBar, ?bool $sync = null): bool
    {
        $sync ??= $this->runSynchronously;

        $jobs = [];
        $jobCount = 0;
        $succeeded = true;

        foreach ($group as $table) {
            $migrationItem = self::getMigrationItem($this->mapping, $table, $this->chunkSizeOverride());

            if (! $migrationItem) {
                $this->error('Invalid migration job. Check if '.$table.' has valid mapping entry.');
                $succeeded = false;

                continue;
            }

            $spawnerJobInstance = $this->makeSpawner($migrationItem, $table, $sync);

            if ($spawnerJobInstance === null) {
                $succeeded = false;

                continue;
            }

            $jobs[$table] = $spawnerJobInstance;
            $jobCount += $spawnerJobInstance->jobCount;
        }

        // Chunks are planned and pushed here in the command process rather
        // than from a queued spawner job. A spawner big enough to matter
        // outruns the worker's timeout and the connection's retry_after, and a
        // released spawner re-dispatches chunks it already dispatched.
        foreach ($jobs as $table => $job) {
            $this->plan[] = [$table, $job->totalCount, $job->jobCount];
        }

        if ($this->dryRun) {
            foreach ($jobs as $table => $job) {
                $this->warnIfSingleChunk($table, $job);
            }

            return $succeeded;
        }

        foreach ($jobs as $table => $job) {
            $this->components->twoColumnDetail(
                $table,
                sprintf(
                    '%s %s, %s',
                    number_format($job->totalCount),
                    Str::plural('row', $job->totalCount),
                    $this->pluralise($job->jobCount, 'job')
                )
            );

            $this->warnIfSingleChunk($table, $job);
        }

        // A synchronous run never reaches a queue, so nothing can be counted
        // from the outside. Advance as each chunk finishes instead.
        $bar = $sync && $jobCount > 0
            ? $this->startProgressBar($jobCount)
            : null;

        foreach ($jobs as $job) {
            $job->handle($bar === null ? null : fn () => $bar->advance());
        }

        if ($bar !== null) {
            $bar->finish();
            $this->newLine(2);
        }

        if ($this->shouldWait($sync)) {
            $succeeded = $this->awaitQueue($progressBar, $jobCount) && $succeeded;
            $this->newLine(2);
        }

        return $succeeded;
    }

    /**
     * A progress bar in the same shape the queue wait uses.
     */
    protected function startProgressBar(int $jobCount): ProgressBar
    {
        $bar = $this->output->createProgressBar($jobCount);
        $bar->setFormat('  %current%/%max% jobs [%bar%] %percent:3s%%');
        $bar->start();

        return $bar;
    }

    /**
     * How long the run has taken, in units a person reads at a glance.
     */
    protected function elapsed(): string
    {
        $seconds = microtime(true) - (float) $this->startedAt;

        if ($seconds < 60) {
            return sprintf('%.1fs', $seconds);
        }

        if ($seconds < 3600) {
            return sprintf('%dm %ds', intdiv((int) $seconds, 60), (int) $seconds % 60);
        }

        return sprintf('%dh %dm', intdiv((int) $seconds, 3600), intdiv((int) $seconds % 3600, 60));
    }

    /**
     * "1 job", "5 jobs".
     */
    protected function pluralise(int $count, string $noun): string
    {
        return number_format($count).' '.Str::plural($noun, $count);
    }

    /**
     * Whether a dispatched group should be waited on.
     */
    protected function shouldWait(?bool $sync = null): bool
    {
        return ! ($sync ?? $this->runSynchronously) && ! $this->skipWaiting;
    }

    protected function chunkSizeOverride(): ?int
    {
        return $this->option('chunk-size') === null ? null : $this->chunkSize;
    }

    /**
     * @return bool Whether every after job was dispatched and none failed.
     */
    public function runAfterJobs(ProgressBar $progressBar): bool
    {
        $jobs = $this->afterJobs;
        $dispatched = 0;

        foreach ($jobs as $job) {
            $this->info('Running after job: '.$job);

            if ($this->runSynchronously) {
                dispatch_sync(new $job);

                continue;
            }

            dispatch(new $job)
                ->onConnection($this->queueConnection)
                ->onQueue($this->queueName);

            $dispatched++;
        }

        if ($this->shouldWait() && $dispatched > 0) {
            return $this->awaitQueue($progressBar, $dispatched);
        }

        return true;
    }

    /**
     * Wait for the migration queue to drain, then report anything that failed.
     *
     * @return bool Whether the queue drained without any job failing.
     */
    public function awaitQueue(ProgressBar $progressBar, int $jobCount): bool
    {
        $failedBefore = $this->failedJobCount();

        // Deliberately no elapsed/estimated/memory. Progress here is driven by
        // queue depth, which moves in bursts as workers pick chunks up, so a
        // linear time estimate is noise; and the memory reading is this
        // command's, not the workers' doing the actual migrating.
        $progressBar->setFormat('  %current%/%max% jobs [%bar%] %percent:3s%%');
        $progressBar->start($jobCount);

        $remaining = $this->getQueueCount();
        $wait = 1;
        $lastChangeAt = $this->now();
        $warnedStall = false;

        $progressBar->setProgress(max(0, $jobCount - $remaining));

        while ($remaining > 0) {
            $this->pause($wait);

            $previous = $remaining;
            $remaining = $this->getQueueCount();

            // Redraw after the poll, so the bar shows what was just observed
            // rather than the depth from the previous round.
            $progressBar->setProgress(max(0, $jobCount - $remaining));

            if ($remaining !== $previous) {
                $lastChangeAt = $this->now();
                $warnedStall = false;
            }
            // Once per stalled stretch, not per poll: the wait carries on
            // because the worker may simply have been started late.
            elseif (! $warnedStall && $this->now() - $lastChangeAt >= static::STALL_WARNING_SECONDS) {
                $warnedStall = true;
                $this->newLine();
                $this->warn(sprintf(
                    'The "%s" queue on the "%s" connection has not changed in %d minutes. No worker appears to be processing it, or a single job is running long. Still waiting.',
                    $this->queueName,
                    $this->queueConnection,
                    intdiv(static::STALL_WARNING_SECONDS, 60)
                ));
            }

            // Responsive while the queue is moving, quiet while it is not.
            $wait = $remaining === $previous
                ? min(self::MAX_POLL_SECONDS, $wait * 2)
                : 1;
        }

        $progressBar->setProgress($jobCount);
        $progressBar->finish();

        return $this->reportFailures($failedBefore);
    }

    /**
     * Seconds, from a clock a test can control.
     */
    protected function now(): float
    {
        return microtime(true);
    }

    /**
     * Wait between queue polls.
     */
    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * Report jobs that landed in failed_jobs while this group was running.
     *
     * Without this a migration can lose thousands of chunks and still print
     * "Migration completed." — the queue is empty either way.
     *
     * @return bool Whether nothing new failed.
     */
    protected function reportFailures(int $failedBefore): bool
    {
        $failed = $this->failedJobCount() - $failedBefore;

        if ($failed <= 0) {
            return true;
        }

        $this->newLine();
        $this->error(sprintf(
            '%s job(s) failed on the "%s" queue. Inspect them with `php artisan queue:failed`.',
            number_format($failed),
            $this->queueName
        ));

        return false;
    }

    /**
     * How many failed jobs are recorded for the migration queue.
     *
     * Returns zero when the application has no failed_jobs table, in which
     * case failures are invisible and the migration cannot report on them.
     */
    protected function failedJobCount(): int
    {
        $connection = config('queue.failed.database');
        $table = config('queue.failed.table') ?? 'failed_jobs';

        if (! Schema::connection($connection)->hasTable($table)) {
            return 0;
        }

        // Anything else going wrong here (a bad connection, a permissions
        // error) propagates: reporting zero failures would make a broken
        // check look like a clean run.
        return DB::connection($connection)
            ->table($table)
            ->where('queue', $this->queueName)
            ->count();
    }

    /**
     * Count the jobs still outstanding on the migration queue.
     *
     * Scoped to the configured queue name so that unrelated application jobs
     * sharing the same connection cannot keep the wait loop spinning forever.
     */
    protected function getQueueCount(): int
    {
        switch ($this->queueDriver()) {
            case 'database':
                return DB::connection($this->queueDatabase())
                    ->table($this->queueTable())
                    ->where('queue', $this->queueName)
                    ->count();

            case 'redis':
                $redis = $this->redisQueueConnection();

                // Reserved jobs are in flight and delayed jobs are waiting to
                // be retried; both still count as outstanding work.
                return $redis->llen("queues:{$this->queueName}")
                    + $redis->zcard("queues:{$this->queueName}:reserved")
                    + $redis->zcard("queues:{$this->queueName}:delayed");

            default:
                throw new \RuntimeException(sprintf(
                    'Unsupported queue connection "%s" (driver "%s").',
                    $this->queueConnection,
                    $this->queueDriver() ?? 'not configured'
                ));
        }
    }

    /**
     * The driver behind the configured queue connection, or null when the
     * connection is not defined.
     */
    protected function queueDriver(): ?string
    {
        return config("queue.connections.{$this->queueConnection}.driver");
    }

    /**
     * Whether the queue's Redis server answers a ping. A connection failure
     * is an unreachable server, not a stack trace; it is handed back through
     * $cause so the error can say why (refused, auth, unknown host).
     */
    protected function redisIsReachable(?\Throwable &$cause = null): bool
    {
        $cause = null;

        try {
            return $this->isRedisPong($this->redisQueueConnection()->ping());
        } catch (\Throwable $e) {
            $cause = $e;

            return false;
        }
    }

    /**
     * Interpret a ping reply. The clients disagree: phpredis returns true,
     * some versions and proxies return "+PONG" or "PONG", and predis returns
     * a Status object whose payload is "PONG". The object is recognised by
     * its getPayload() method so predis does not need to be installed.
     */
    protected function isRedisPong(mixed $reply): bool
    {
        if ($reply === true) {
            return true;
        }

        if (is_string($reply)) {
            return ltrim($reply, '+') === 'PONG';
        }

        if (is_object($reply) && method_exists($reply, 'getPayload')) {
            return $reply->getPayload() === 'PONG';
        }

        return false;
    }

    /**
     * The database connection the queue driver stores its jobs on, or null for
     * the application default.
     */
    protected function queueDatabase(): ?string
    {
        return config("queue.connections.{$this->queueConnection}.connection");
    }

    /**
     * The table the database queue driver stores its jobs in.
     */
    protected function queueTable(): string
    {
        return config("queue.connections.{$this->queueConnection}.table") ?? 'jobs';
    }

    /**
     * The Redis connection the queue driver is configured to use.
     */
    protected function redisQueueConnection()
    {
        return Redis::connection(
            config("queue.connections.{$this->queueConnection}.connection") ?? 'default'
        );
    }

    /**
     * @return bool Whether every dependency group was dispatched.
     */
    public function migrateAllTables(int $start_group = 0): bool
    {
        $succeeded = true;
        $progressBar = $this->output->createProgressBar(1);

        if (empty($this->dependencyMapping)) {
            $this->warn('No dependency groups are configured, so --all has nothing to migrate. Populate table_dependency_groups in config/laravel-migration.php.');
        }

        $this->warnAboutUngroupedTables();

        foreach ($this->dependencyMapping as $index => $group) {
            if ($start_group > $index) {
                continue; // Skip groups until we reach the current group.
            }

            if (! $this->dryRun) {
                $this->components->info('Group '.$index);
            }

            $succeeded = $this->migrateJobGroup($group, $progressBar) && $succeeded;
        }

        if ($this->dryRun) {
            $this->reportPlan();

            return $succeeded;
        }

        if (! empty($this->afterJobs)) {
            $this->components->info('After jobs');
            $succeeded = $this->runAfterJobs($progressBar) && $succeeded;
        }

        $this->reportSummary();

        return $succeeded;
    }

    /**
     * What actually moved, and how long it took. A migration runs for long
     * enough that "it finished" on its own is not a useful closing line.
     */
    protected function reportSummary(): void
    {
        $rows = array_sum(array_column($this->plan, 1));
        $jobs = array_sum(array_column($this->plan, 2));

        $this->components->info(sprintf(
            'Migrated %s from %s in %s%s',
            $this->pluralise($rows, 'row'),
            $this->pluralise(count($this->plan), 'table'),
            $this->pluralise($jobs, 'job'),
            $this->startedAt === null ? '' : sprintf(' — %s', $this->elapsed())
        ));
    }

    /**
     * Tables that have a job mapping but appear in no dependency group are
     * never touched by --all. That is almost always an oversight, and it is
     * otherwise completely silent.
     */
    protected function warnAboutUngroupedTables(): void
    {
        $grouped = collect($this->dependencyMapping)->flatten()->all();

        $ungrouped = array_values(array_diff(array_keys($this->mapping), $grouped));

        if ($ungrouped === []) {
            return;
        }

        $this->warn(sprintf(
            '%s mapped but not listed in any dependency group, so --all will skip %s: %s.',
            count($ungrouped) === 1 ? 'This table is' : 'These tables are',
            count($ungrouped) === 1 ? 'it' : 'them',
            implode(', ', $ungrouped)
        ));
    }

    /**
     * A table with no key to split by is one job carrying every row, so a
     * large one can run out of time or memory as a single job. An empty table
     * plans no job and has nothing to warn about.
     */
    protected function warnIfSingleChunk(string $table, MigrationJobSpawner $job): void
    {
        if ($job->singleChunk && $job->jobCount > 0) {
            $this->warn(sprintf(
                '%s has no primary key or non-null unique index, so it runs as one job holding every row, and a large table can run out of time or memory.',
                $table
            ));
        }
    }

    /**
     * Render what a run would dispatch.
     */
    protected function reportPlan(): void
    {
        $this->newLine();

        if ($this->plan === []) {
            $this->warn('Nothing would be dispatched.');

            return;
        }

        $this->table(
            ['Table', 'Rows', 'Jobs'],
            array_map(
                fn (array $row): array => [$row[0], number_format($row[1]), number_format($row[2])],
                $this->plan
            )
        );

        $this->info(sprintf(
            'Dry run: %s rows across %s tables would be migrated in %s jobs. Nothing was dispatched.',
            number_format(array_sum(array_column($this->plan, 1))),
            number_format(count($this->plan)),
            number_format(array_sum(array_column($this->plan, 2)))
        ));
    }

    /**
     * @return bool Whether the table was migrated.
     */
    public function migrateTable(string $table, bool $sync = false): bool
    {
        $migrationItem = self::getMigrationItem($this->mapping, $table, $this->chunkSizeOverride());

        if (! array_key_exists($table, $this->mapping) || $migrationItem === null) {
            $this->error('The table '.$table.' does not exist in our job mapping, or the migration job does not exist.');

            return false;
        }

        // A single table is a group of one. In process unless --queue, and
        // --sync still keeps a --queue run in process, as it does for --all.
        $succeeded = $this->migrateJobGroup(
            [$table],
            $this->output->createProgressBar(1),
            $sync || $this->runSynchronously
        );

        if ($this->dryRun) {
            if ($succeeded) {
                $this->reportPlan();
            }

            return $succeeded;
        }

        // A table that could not be planned stops at its error, with no
        // summary of the nothing that moved. A --queue run that was planned
        // still reports, because its wait can fail after the table was
        // dispatched.
        if (! $succeeded && ($sync || $this->plan === [])) {
            return false;
        }

        $this->reportSummary();

        return $succeeded;
    }

    /**
     * Build the spawner for one table, reporting a configuration problem as a
     * command error rather than letting it surface as an uncaught exception.
     *
     * @param  array<string, mixed>  $migrationItem
     */
    protected function makeSpawner(array $migrationItem, string $table, bool $sync): ?MigrationJobSpawner
    {
        try {
            return new MigrationJobSpawner(
                $migrationItem['job'],
                $this->connection,
                $table,
                self::getTableNameExpression($table, $this->connection),
                $migrationItem['wheres'],
                $migrationItem['joins'],
                $migrationItem['chunk_size'],
                $sync,
                $migrationItem['columns'],
            );
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return null;
        }
    }

    /**
     * The source table name, quoted by the source connection's grammar.
     *
     * On MySQL and MariaDB a dot stays part of one table identifier, which is
     * how legacy tables with a dot in their name have always been handled.
     * On every other driver it separates schema and table, so a PostgreSQL
     * source can be read as `schema.table`. See SourceIdentifiers.
     *
     * @param  string|null  $connection  The source connection, or null for the configured one.
     */
    public static function getTableNameExpression(string $table, ?string $connection = null): Expression
    {
        return new Expression(SourceIdentifiers::for($connection)->table($table));
    }

    public static function getMigrationItem(string|array $mapping, string $table, ?int $chunkSizeOverride = null): ?array
    {
        $chunkSize = $chunkSizeOverride ?? config('laravel-migration.default_chunk_size');
        $migrationItem = $mapping[$table] ?? null;

        if (is_null($migrationItem)) {
            return null;
        }

        if (is_string($migrationItem)) {
            if (! class_exists($migrationItem)) {
                return null;
            }

            return [
                'job' => $migrationItem,
                'wheres' => [],
                'joins' => [],
                'columns' => [],
                'chunk_size' => $chunkSize,
            ];
        }

        if (! class_exists($migrationItem['job'])) {
            return null;
        }

        return [
            'job' => $migrationItem['job'],
            'wheres' => $migrationItem['wheres'] ?? [],
            'joins' => $migrationItem['joins'] ?? [],
            'columns' => $migrationItem['columns'] ?? [],
            'chunk_size' => $chunkSizeOverride ?? $migrationItem['chunk_size'] ?? $chunkSize,
        ];
    }
}
