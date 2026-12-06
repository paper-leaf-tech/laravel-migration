<?php

return [

    /*
     * The database connection which data is migrated from. Create this
     * connection in config/database.php under the 'connections' key.
     * By default it will use the 'migration' connection.
     */
    'database_connection' => env('MIGRATION_SOURCE_CONNECTION', 'migration'),

    /**
     * The name of the queue to place migration jobs on.
     * Defaults to "default".
     */
    'queue_name' => env('MIGRATION_QUEUE_NAME', 'default'),

    /**
     * The queue connection to use for migration jobs. Can either be database, which
     * requires the jobs table, or it can be redis.
     */
    'queue_connection' => env('MIGRATION_QUEUE_CONNECTION', 'database'),

    /**
     * The default chunk size for migration jobs. This value represents how many
     * records will be processed per job.
     */
    'default_chunk_size' => env('MIGRATION_CHUNK_SIZE', 500),

    /**
     * The case of the column aliases a migration job reads ($item->U_FNAME).
     * Aliases are the table's initials plus the column name, and are quoted,
     * so this is the case the job sees on every driver:
     *
     *   null       Driver default: "upper" on PostgreSQL, which folds unquoted
     *              legacy UPPER_CASE names to lower case, and "preserve"
     *              everywhere else.
     *   "upper"    Always upper case.
     *   "lower"    Always lower case.
     *   "preserve" The case the source catalog reports.
     */
    'alias_case' => env('MIGRATION_ALIAS_CASE'),

    /**
     * The mapping for old table names to migration job classes. You can either provide
     * a value of a single migration job or an array containing a required job key, and
     * optional wheres, joins, and chunk_size keys.
     *
     * A dot in a table name is read as schema.table on PostgreSQL, SQLite and
     * SQL Server sources ('legacy.user_account'). On MySQL and MariaDB it
     * stays part of one table name, as it always has.
     */
    'table_job_mapping' => [
        // 'USERS' => \App\Jobs\Migration\UsersMigrationJob::class,

        // 'COMPANIES' => [
        //     // The job class for this migration job.
        //     'job' => \App\Jobs\Migration\CompaniesMigrationJob::class,

        //     // Optionally provide WHERE conditions for the source database query.
        //     // These are applied verbatim, so quote identifiers and literals as the
        //     // source engine expects (backticks are MySQL only).
        //     'wheres' => [
        //         '(account_locked = 0)',
        //         "(created_at < '2020-01-01')",
        //     ],

        //     // Optionally provide an override chunk size if the job performs a lot of work.
        //     'chunk_size' => 500,

        //     // Optionally restrict which columns the chunk queries select.
        //     // Without this every column of every table involved is read
        //     // from the source and carried in each job's queue payload,
        //     // which is wasteful on wide legacy tables. The base table's
        //     // key (its primary key, or the unique index used in its place)
        //     // is always included; a table with neither gets nothing added.
        //     // Qualify a name with its table when a join would make it
        //     // ambiguous.
        //     'columns' => [
        //         'NAME',
        //         'ACCOUNT_STATUS',
        //         'USERS.EMAIL_ADDR',
        //     ],

        //     // Optionally provide join conditions to query multiple tables.
        //     // Only 'table', 'first' and 'second' are required; 'operator'
        //     // defaults to '=' and 'type' defaults to 'inner'.
        //     'joins' => [
        //         [
        //             'table' => '',
        //             'first' => '',
        //             'operator' => '=',
        //             'second' => '',
        //             'type' => 'LEFT',
        //         ],
        //     ],
        // ],
    ],

    /**
     * Define groups of migration items which are dependant on one another.
     * Migration jobs within the same group are independent of each other.
     * Migration jobs in later groups depend on jobs in previous groups running first.
     */
    'table_dependency_groups' => [
        // // Group 0
        // [
        //     'USERS',
        //     'COMPANIES',
        // ],
        // // Group 1
        // [
        //     'USER_COMPANY', // Dependant on USERS and COMPANIES
        // ]
    ],

    /**
     * Optional jobs to run after migrating all tables has been completed.
     */
    'after_jobs' => [
        // \App\Jobs\Migration\AfterJobExample::class,
    ],
];
