<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Builds the schema in a throw-away in-memory SQLite database (phpunit.xml sets
 * DB_CONNECTION=sqlite, DB_DATABASE=:memory:), one fresh database per test.
 *
 * Safety: refuses to run unless the default connection really is SQLite :memory:,
 * so these tests can never touch the MySQL development database.
 *
 * It runs every real migration in order, except two that use MySQL-only SQL:
 *  - 000029 widens the store_user.role ENUM with 'sales' (ALTER ... MODIFY): skipped.
 *    These tests don't use the sales role.
 *  - 000030 adds orders.sales_user_id, then backfills it with an UPDATE ... JOIN: the
 *    column is added the same way; the backfill is skipped (the database starts empty).
 * The project's migration files are not modified.
 */
trait BuildsIsolatedSqliteSchema
{
    protected function buildIsolatedSqliteSchema(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException(sprintf(
                'Refusing to build the test schema on [%s] database [%s]; tests must use in-memory SQLite.',
                $connection->getDriverName(), $connection->getDatabaseName(),
            ));
        }

        // MySQL HOUR(), used by the existing Sales report query; SQLite has no such function.
        $pdo = $connection->getPdo();
        $hour = fn ($value) => $value === null ? null : (int) date('G', strtotime($value));
        method_exists($pdo, 'createFunction')
            ? $pdo->createFunction('HOUR', $hour, 1)
            : $pdo->sqliteCreateFunction('HOUR', $hour, 1);

        $sqliteEquivalents = [
            '2024_01_01_000029_add_sales_role_to_store_user' => function () {},
            '2024_01_01_000030_add_sales_user_to_orders' => function () {
                Schema::table('orders', function (Blueprint $table) {
                    $table->foreignId('sales_user_id')->nullable()->after('customer_id')
                        ->constrained('users')->nullOnDelete();
                });
            },
        ];

        $migrator = $this->app->make('migrator');
        foreach ($migrator->getMigrationFiles(database_path('migrations')) as $name => $path) {
            if (isset($sqliteEquivalents[$name])) {
                $sqliteEquivalents[$name]();
                continue;
            }
            $this->migrationInstance($path)->up();
        }
    }

    protected function migrationInstance(string $path): object
    {
        return require $path;
    }
}
