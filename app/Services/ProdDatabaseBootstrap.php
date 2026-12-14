<?php

namespace App\Services;

use App\Support\SchemaForeignKeys;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class ProdDatabaseBootstrap
{
    public const SQL_SNAPSHOT_RELATIVE = 'snapshots/prod-bootstrap.sql.gz';

    public const JSON_SNAPSHOT_RELATIVE = 'snapshots/prod-bootstrap.json.gz';

    /**
     * @var list<string>
     */
    public const SKIP_TABLES = [
        'migrations',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'password_reset_tokens',
        'legacy_data_imports',
        'sqlite_sequence',
        // CRM contacts — never overwrite prod from local bootstrap dump
        'contacts',
        'directory_contacts',
        'directory_contact_stages',
        'directory_contact_comments',
        'directory_contact_persons',
    ];

    public static function sqlSnapshotPath(): string
    {
        return database_path(self::SQL_SNAPSHOT_RELATIVE);
    }

    public static function snapshotPath(): string
    {
        return is_file(self::sqlSnapshotPath())
            ? self::sqlSnapshotPath()
            : database_path(self::JSON_SNAPSHOT_RELATIVE);
    }

    public static function hasSnapshot(): bool
    {
        return is_file(self::sqlSnapshotPath())
            || is_file(database_path(self::JSON_SNAPSHOT_RELATIVE));
    }

    public static function dumpChecksum(): ?string
    {
        $path = self::snapshotPath();

        if (! is_file($path)) {
            return null;
        }

        return hash_file('sha256', $path) ?: null;
    }

    public static function alreadyImported(): bool
    {
        if (! Schema::hasTable('legacy_data_imports')) {
            return false;
        }

        $checksum = self::dumpChecksum();

        if ($checksum === null) {
            return DB::table('legacy_data_imports')->exists();
        }

        return DB::table('legacy_data_imports')->where('checksum', $checksum)->exists();
    }

    /**
     * @return array{tables: int, rows: int, path: string}
     */
    public static function exportFromSqlite(?string $sqlitePath = null): array
    {
        $sqlitePath ??= database_path('database.sqlite');

        if (! is_file($sqlitePath)) {
            throw new RuntimeException('SQLite database not found at '.$sqlitePath);
        }

        $config = config('database.connections.sqlite');
        $config['database'] = $sqlitePath;
        config(['database.connections.sqlite_snapshot' => $config]);

        $connection = DB::connection('sqlite_snapshot');

        $tables = collect($connection->select(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        ))->pluck('name')
            ->reject(fn (string $name): bool => in_array($name, self::SKIP_TABLES, true))
            ->values()
            ->all();

        $sql = [
            'SET NAMES utf8mb4;',
            'SET FOREIGN_KEY_CHECKS=0;',
            'SET UNIQUE_CHECKS=0;',
        ];

        $rowCount = 0;

        foreach ($tables as $table) {
            $quotedTable = self::quoteIdentifier($table);
            $sql[] = 'DELETE FROM '.$quotedTable.';';

            $rows = $connection->table($table)->get();

            if ($rows->isEmpty()) {
                continue;
            }

            $columns = array_keys((array) $rows->first());
            $quotedColumns = implode(', ', array_map(self::quoteIdentifier(...), $columns));

            foreach ($rows->chunk(50) as $chunk) {
                $values = [];

                foreach ($chunk as $row) {
                    $rowCount++;
                    $cells = [];

                    foreach ($columns as $column) {
                        $cells[] = self::toSqlLiteral(((array) $row)[$column] ?? null);
                    }

                    $values[] = '('.implode(', ', $cells).')';
                }

                $sql[] = 'INSERT INTO '.$quotedTable.' ('.$quotedColumns.') VALUES '.implode(', ', $values).';';
            }
        }

        $sql[] = 'SET UNIQUE_CHECKS=1;';
        $sql[] = 'SET FOREIGN_KEY_CHECKS=1;';

        $directory = dirname(self::sqlSnapshotPath());
        File::ensureDirectoryExists($directory);

        $encoded = gzencode(implode("\n", $sql)."\n", 9);

        if ($encoded === false) {
            throw new RuntimeException('Failed to gzip the MySQL dump.');
        }

        File::put(self::sqlSnapshotPath(), $encoded);

        return [
            'tables' => count($tables),
            'rows' => $rowCount,
            'path' => self::sqlSnapshotPath(),
        ];
    }

    /**
     * @return array{tables: int, rows: int}
     */
    public static function importToMysql(bool $force = false): array
    {
        $driver = Schema::getConnection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Prod bootstrap import only runs on MySQL/MariaDB (current: '.$driver.').');
        }

        if (! $force && self::alreadyImported()) {
            throw new RuntimeException('This dump was already imported. Use --force to replace it.');
        }

        if (is_file(self::sqlSnapshotPath())) {
            return self::importSqlDump($force);
        }

        return self::importJsonSnapshot($force);
    }

    /**
     * @return array{tables: int, rows: int}
     */
    private static function importSqlDump(bool $force): array
    {
        $decoded = gzdecode((string) File::get(self::sqlSnapshotPath()));

        if ($decoded === false) {
            throw new RuntimeException('Could not read gzip MySQL dump.');
        }

        $statements = preg_split('/;\s*\R/', $decoded) ?: [];
        $executed = 0;
        $touched = [];

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::statement('SET UNIQUE_CHECKS=0');
        DB::statement('SET SQL_SAFE_UPDATES=0');

        try {
            // Always rebuild — leftover year/month unique is FK-pinned on Cloud MySQL.
            self::rebuildEmployeeMonthlyPaymentsTable();

            // Always empty application tables first. Dump DELETEs alone are not enough when
            // a previous import failed mid-way or live data already has the same primary keys.
            self::wipeImportableTables();

            foreach ($statements as $statement) {
                $statement = trim($statement);

                if ($statement === '' || str_starts_with($statement, '--')) {
                    continue;
                }

                // Redundant after wipe; skip so a failed DELETE cannot block the import.
                if (preg_match('/^DELETE FROM `/i', $statement) === 1) {
                    continue;
                }

                $adapted = self::adaptStatementForMysql($statement);

                if ($adapted === null) {
                    continue;
                }

                try {
                    DB::unprepared($adapted);
                } catch (Throwable $statementError) {
                    // One table must not block users/login — rebuild EMP and retry once, then skip.
                    if (preg_match('/^INSERT INTO `employee_monthly_payments`/i', $adapted) !== 1) {
                        throw $statementError;
                    }

                    self::rebuildEmployeeMonthlyPaymentsTable();

                    try {
                        DB::unprepared($adapted);
                    } catch (Throwable) {
                        continue;
                    }
                }

                $executed++;

                if (preg_match('/^INSERT INTO `([^`]+)`/i', $adapted, $match) === 1) {
                    $touched[$match[1]] = true;
                }
            }

            foreach (array_keys($touched) as $table) {
                self::resetAutoIncrement($table);
            }

            self::recordImport('mysql-dump', $force);
        } catch (Throwable $e) {
            DB::statement('SET UNIQUE_CHECKS=1');
            DB::statement('SET FOREIGN_KEY_CHECKS=1');

            throw $e;
        }

        DB::statement('SET UNIQUE_CHECKS=1');
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        return [
            'tables' => $executed,
            'rows' => $executed,
        ];
    }

    /**
     * Drop leftover year/month columns/indexes that conflict with payment_date dumps.
     *
     * Cloud MySQL kept the composite unique because the employee_id FK sits on that
     * index — DROP INDEX fails until every FK is removed via information_schema.
     * If the unique still remains, rebuild the table (safe: wipe runs next).
     */
    private static function repairEmployeeMonthlyPaymentsSchema(): void
    {
        if (! Schema::hasTable('employee_monthly_payments')) {
            self::rebuildEmployeeMonthlyPaymentsTable();

            return;
        }

        self::dropForeignKeysReferencingTable('employee_monthly_payments');
        self::dropAllForeignKeysOnTable('employee_monthly_payments');

        $keepUnique = 'employee_monthly_payments_employee_id_payment_date_unique';
        $toDrop = [];

        foreach (DB::select('SHOW INDEX FROM `employee_monthly_payments`') as $row) {
            $name = (string) ($row->Key_name ?? '');
            if ($name === '' || $name === 'PRIMARY' || $name === $keepUnique) {
                continue;
            }

            $nonUnique = (int) ($row->Non_unique ?? 1);
            $column = strtolower((string) ($row->Column_name ?? ''));
            $nameLower = strtolower($name);

            if ($nonUnique === 0
                || str_contains($nameLower, 'year_month')
                || in_array($column, ['year', 'month'], true)) {
                $toDrop[$name] = true;
            }
        }

        foreach ([
            'employee_monthly_payments_employee_id_year_month_unique',
            'employee_monthly_payments_employee_id_year_month_un',
            'employee_monthly_payments_year_month_index',
        ] as $known) {
            $toDrop[$known] = true;
        }

        foreach (array_keys($toDrop) as $name) {
            $safe = str_replace('`', '', $name);
            try {
                DB::statement("ALTER TABLE `employee_monthly_payments` DROP INDEX `{$safe}`");
            } catch (Throwable) {
                // Already gone.
            }
        }

        foreach (['year', 'month'] as $column) {
            if (! Schema::hasColumn('employee_monthly_payments', $column)) {
                continue;
            }

            try {
                DB::statement("ALTER TABLE `employee_monthly_payments` DROP COLUMN `{$column}`");
            } catch (Throwable) {
                // Already gone.
            }
        }

        $stillBroken = collect(DB::select('SHOW INDEX FROM `employee_monthly_payments`'))
            ->contains(function (object $row) use ($keepUnique): bool {
                $name = strtolower((string) ($row->Key_name ?? ''));

                return str_contains($name, 'year_month')
                    || (
                        (int) ($row->Non_unique ?? 1) === 0
                        && ($row->Key_name ?? '') !== 'PRIMARY'
                        && ($row->Key_name ?? '') !== $keepUnique
                        && in_array(strtolower((string) ($row->Column_name ?? '')), ['year', 'month'], true)
                    );
            });

        if ($stillBroken || Schema::hasColumn('employee_monthly_payments', 'year') || Schema::hasColumn('employee_monthly_payments', 'month')) {
            self::rebuildEmployeeMonthlyPaymentsTable();

            return;
        }

        $hasPaymentDateUnique = collect(DB::select('SHOW INDEX FROM `employee_monthly_payments`'))
            ->contains(fn (object $row): bool => ($row->Key_name ?? null) === $keepUnique);

        if (Schema::hasColumn('employee_monthly_payments', 'payment_date') && ! $hasPaymentDateUnique) {
            try {
                Schema::table('employee_monthly_payments', function (Blueprint $table): void {
                    $table->unique(['employee_id', 'payment_date']);
                });
            } catch (Throwable) {
                // May already exist under another name.
            }
        }

        if (! SchemaForeignKeys::hasOnColumn('employee_monthly_payments', 'employee_id')) {
            Schema::table('employee_monthly_payments', function (Blueprint $table): void {
                $table->foreign('employee_id')
                    ->references('id')
                    ->on('employees')
                    ->cascadeOnDelete();
            });
        }
    }

    private static function dropAllForeignKeysOnTable(string $table): void
    {
        $schema = Schema::getConnection()->getDatabaseName();
        $safeTable = str_replace('`', '', $table);

        $fks = DB::select(
            'SELECT CONSTRAINT_NAME AS name
             FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = ?
               AND TABLE_NAME = ?
               AND CONSTRAINT_TYPE = ?',
            [$schema, $safeTable, 'FOREIGN KEY'],
        );

        foreach ($fks as $fk) {
            $safe = str_replace('`', '', (string) ($fk->name ?? ''));
            if ($safe === '') {
                continue;
            }

            try {
                DB::statement("ALTER TABLE `{$safeTable}` DROP FOREIGN KEY `{$safe}`");
            } catch (Throwable) {
                // Already gone.
            }
        }
    }

    /**
     * Drop FKs on other tables that reference the given table.
     */
    private static function dropForeignKeysReferencingTable(string $table): void
    {
        $schema = Schema::getConnection()->getDatabaseName();
        $safeTable = str_replace('`', '', $table);

        $fks = DB::select(
            'SELECT TABLE_NAME AS tbl, CONSTRAINT_NAME AS name
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE REFERENCED_TABLE_SCHEMA = ?
               AND REFERENCED_TABLE_NAME = ?
               AND CONSTRAINT_NAME IS NOT NULL',
            [$schema, $safeTable],
        );

        foreach ($fks as $fk) {
            $tbl = str_replace('`', '', (string) ($fk->tbl ?? ''));
            $name = str_replace('`', '', (string) ($fk->name ?? ''));
            if ($tbl === '' || $name === '') {
                continue;
            }

            try {
                DB::statement("ALTER TABLE `{$tbl}` DROP FOREIGN KEY `{$name}`");
            } catch (Throwable) {
                // Already gone.
            }
        }
    }

    /**
     * Recreate employee_monthly_payments without legacy year/month uniques.
     * Data is wiped immediately after repair during bootstrap import.
     */
    private static function rebuildEmployeeMonthlyPaymentsTable(): void
    {
        self::dropForeignKeysReferencingTable('employee_monthly_payments');
        self::dropAllForeignKeysOnTable('employee_monthly_payments');

        DB::statement('DROP TABLE IF EXISTS `employee_monthly_payments`');

        // Create without FKs first so a missing related table cannot abort bootstrap.
        Schema::create('employee_monthly_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('payment_date')->nullable();
            $table->decimal('base_salary', 12, 2)->default(0);
            $table->decimal('bonus_payment', 12, 2)->nullable();
            $table->text('comment')->nullable();
            $table->boolean('is_paid')->default(false);
            $table->timestamp('paid_at')->nullable();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('employee_payment_report_id')->nullable();
            $table->decimal('gross_amount', 12, 2)->nullable();
            $table->decimal('npd_amount', 12, 2)->nullable();
            $table->decimal('sodra_employee_amount', 12, 2)->nullable();
            $table->decimal('gpm_amount', 12, 2)->nullable();
            $table->decimal('net_amount', 12, 2)->nullable();
            $table->decimal('sodra_employer_amount', 12, 2)->nullable();
            $table->unsignedBigInteger('payslip_document_id')->nullable();
            $table->unsignedBigInteger('payslip_en_document_id')->nullable();
            $table->timestamp('payslip_generated_at')->nullable();
            $table->timestamp('payslip_sent_at')->nullable();
            $table->string('payslip_sent_to')->nullable();
            $table->string('payslip_send_status', 32)->nullable();
            $table->text('payslip_send_error')->nullable();
            $table->unsignedBigInteger('payslip_sent_by')->nullable();
            $table->unsignedBigInteger('bonus_order_document_id')->nullable();
            $table->unsignedBigInteger('shareholder_decision_document_id')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'payment_date'], 'emp_mp_employee_payment_date_uq');
            $table->index('payment_date', 'emp_mp_payment_date_idx');
        });

        $fkSpecs = [
            ['employee_id', 'employees', 'emp_mp_employee_fk', 'cascade'],
            ['employee_payment_report_id', 'employee_payment_reports', 'emp_payments_report_fk', 'null'],
            ['payslip_document_id', 'documents', 'emp_mp_payslip_doc_fk', 'null'],
            ['payslip_en_document_id', 'documents', 'emp_mp_payslip_en_doc_fk', 'null'],
            ['payslip_sent_by', 'users', 'emp_mp_payslip_sent_by_fk', 'null'],
            ['bonus_order_document_id', 'documents', 'emp_mp_bonus_order_doc_fk', 'null'],
            ['shareholder_decision_document_id', 'documents', 'emp_mp_shareholder_doc_fk', 'null'],
        ];

        foreach ($fkSpecs as [$column, $onTable, $name, $onDelete]) {
            if (! Schema::hasTable($onTable) || ! Schema::hasColumn('employee_monthly_payments', $column)) {
                continue;
            }

            SchemaForeignKeys::ensure(
                'employee_monthly_payments',
                $column,
                $onTable,
                $name,
                $onDelete,
            );
        }

        if (Schema::hasTable('bank_statement_transactions')
            && Schema::hasColumn('bank_statement_transactions', 'employee_monthly_payment_id')) {
            SchemaForeignKeys::ensure(
                'bank_statement_transactions',
                'employee_monthly_payment_id',
                'employee_monthly_payments',
                'bst_emp_monthly_pay_fk',
                'null',
            );
        }
    }

    /**
     * Remove all rows from importable tables so the dump can replace live data cleanly.
     */
    private static function wipeImportableTables(): void
    {
        $tables = collect(DB::select('SHOW TABLES'))
            ->map(function (object $row): string {
                $values = array_values((array) $row);

                return (string) ($values[0] ?? '');
            })
            ->filter(fn (string $name): bool => $name !== '')
            ->reject(fn (string $name): bool => in_array($name, self::SKIP_TABLES, true))
            ->values()
            ->all();

        if ($tables === []) {
            throw new RuntimeException('Bootstrap wipe found zero tables — refusing to import into an unknown schema.');
        }

        foreach ($tables as $table) {
            $quoted = self::quoteIdentifier($table);
            // TRUNCATE is faster and resets AI; fall back to DELETE if unsupported.
            try {
                DB::unprepared('TRUNCATE TABLE '.$quoted);
            } catch (Throwable) {
                DB::unprepared('DELETE FROM '.$quoted);
            }
        }
    }

    /**
     * @return array{tables: int, rows: int}
     */
    private static function importJsonSnapshot(bool $force): array
    {
        $path = database_path(self::JSON_SNAPSHOT_RELATIVE);

        if (! is_file($path)) {
            throw new RuntimeException('Snapshot missing: '.$path);
        }

        $decoded = gzdecode((string) File::get($path));

        if ($decoded === false) {
            throw new RuntimeException('Could not read gzip snapshot.');
        }

        /** @var array{tables?: array<string, list<array<string, mixed>>>} $payload */
        $payload = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        $tables = $payload['tables'] ?? [];

        if ($tables === []) {
            throw new RuntimeException('Snapshot contains no tables.');
        }

        $importedTables = 0;
        $importedRows = 0;

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::statement('SET UNIQUE_CHECKS=0');
        DB::statement('SET SQL_SAFE_UPDATES=0');

        try {
            self::wipeImportableTables();

            DB::transaction(function () use ($tables, $force, &$importedTables, &$importedRows): void {
                foreach ($tables as $table => $rows) {
                    if (! Schema::hasTable($table) || in_array($table, self::SKIP_TABLES, true)) {
                        continue;
                    }

                    $columns = Schema::getColumnListing($table);

                    foreach (array_chunk($rows, 100) as $chunk) {
                        $prepared = [];

                        foreach ($chunk as $row) {
                            $filtered = [];

                            foreach ($row as $column => $value) {
                                if (! in_array($column, $columns, true)) {
                                    continue;
                                }

                                $filtered[$column] = $value;
                            }

                            if ($filtered !== []) {
                                $prepared[] = $filtered;
                            }
                        }

                        if ($prepared !== []) {
                            DB::table($table)->insert($prepared);
                            $importedRows += count($prepared);
                        }
                    }

                    $importedTables++;
                    self::resetAutoIncrement($table);
                }

                self::recordImport('sqlite-snapshot', $force);
            });
        } catch (Throwable $e) {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');

            throw $e;
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        return [
            'tables' => $importedTables,
            'rows' => $importedRows,
        ];
    }

    private static function recordImport(string $source, bool $force): void
    {
        if (! Schema::hasTable('legacy_data_imports')) {
            return;
        }

        if ($force) {
            DB::table('legacy_data_imports')->delete();
        }

        $payload = [
            'source' => $source,
            'imported_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('legacy_data_imports', 'checksum')) {
            $payload['checksum'] = self::dumpChecksum();
        }

        DB::table('legacy_data_imports')->insert($payload);
    }

    private static function resetAutoIncrement(string $table): void
    {
        if (! Schema::hasColumn($table, 'id')) {
            return;
        }

        $max = (int) DB::table($table)->max('id');
        $next = $max > 0 ? $max + 1 : 1;
        $quoted = self::quoteIdentifier($table);

        DB::statement("ALTER TABLE {$quoted} AUTO_INCREMENT = {$next}");
    }

    /**
     * SQLite may still have columns that MySQL migrations already dropped.
     * Skip missing tables and drop unknown columns from INSERT statements.
     */
    private static function adaptStatementForMysql(string $statement): ?string
    {
        if (preg_match('/^DELETE FROM `([^`]+)`$/i', $statement, $match) === 1) {
            $table = $match[1];

            if (! Schema::hasTable($table) || in_array($table, self::SKIP_TABLES, true)) {
                return null;
            }

            return $statement;
        }

        if (preg_match('/^INSERT INTO `([^`]+)` \((.+)\) VALUES\s+(.+)$/is', $statement, $match) !== 1) {
            return $statement;
        }

        $table = $match[1];

        if (! Schema::hasTable($table) || in_array($table, self::SKIP_TABLES, true)) {
            return null;
        }

        preg_match_all('/`([^`]+)`/', $match[2], $columnMatches);
        $dumpColumns = $columnMatches[1];
        $schemaColumns = Schema::getColumnListing($table);
        $keepIndexes = [];
        $keepColumns = [];

        foreach ($dumpColumns as $index => $column) {
            if (in_array($column, $schemaColumns, true)) {
                $keepIndexes[] = $index;
                $keepColumns[] = $column;
            }
        }

        if ($keepColumns === []) {
            return null;
        }

        $decimalMaxes = self::decimalColumnAbsMaxes($table);
        $needsRewrite = count($keepColumns) !== count($dumpColumns) || $decimalMaxes !== [];

        if (! $needsRewrite) {
            return $statement;
        }

        $rows = self::parseSqlValueGroups($match[3]);
        $values = [];

        foreach ($rows as $row) {
            if (count($row) !== count($dumpColumns)) {
                throw new RuntimeException("Dump row for {$table} has ".count($row).' values but '.count($dumpColumns).' columns.');
            }

            $cells = [];

            foreach ($keepIndexes as $index) {
                $column = $dumpColumns[$index];
                $literal = $row[$index];

                if (isset($decimalMaxes[$column])) {
                    $literal = self::clampDecimalLiteral($literal, $decimalMaxes[$column]);
                }

                $cells[] = $literal;
            }

            $values[] = '('.implode(', ', $cells).')';
        }

        $quotedColumns = implode(', ', array_map(self::quoteIdentifier(...), $keepColumns));

        return 'INSERT INTO '.self::quoteIdentifier($table).' ('.$quotedColumns.') VALUES '.implode(', ', $values);
    }

    /**
     * @return array<string, float> column => max absolute value for DECIMAL/NUMERIC
     */
    private static function decimalColumnAbsMaxes(string $table): array
    {
        $maxes = [];

        foreach (Schema::getColumns($table) as $column) {
            $type = strtolower((string) ($column['type_name'] ?? $column['type'] ?? ''));

            if (! str_contains($type, 'decimal') && ! str_contains($type, 'numeric')) {
                continue;
            }

            $precision = (int) ($column['numeric_precision'] ?? 12);
            $scale = (int) ($column['numeric_scale'] ?? 2);

            if ($precision <= $scale) {
                $precision = 12;
                $scale = 2;
            }

            // DECIMAL(P,S) max is (10^(P-S) - 10^(-S)).
            $maxes[$column['name']] = (10 ** ($precision - $scale)) - (10 ** (-1 * $scale));
        }

        return $maxes;
    }

    private static function clampDecimalLiteral(string $literal, float $absMax): string
    {
        $trimmed = trim($literal);

        if ($trimmed === '' || strcasecmp($trimmed, 'NULL') === 0 || str_starts_with($trimmed, "'")) {
            return $literal;
        }

        if (! is_numeric($trimmed)) {
            return $literal;
        }

        $value = (float) $trimmed;

        if (abs($value) <= $absMax) {
            return $trimmed;
        }

        // Corrupt SQLite money values (e.g. invoices.vat) must not abort MySQL import.
        return '0';
    }

    /**
     * @return list<list<string>>
     */
    private static function parseSqlValueGroups(string $sql): array
    {
        $rows = [];
        $currentRow = [];
        $current = '';
        $inString = false;
        $depth = 0;
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if ($inString) {
                $current .= $char;

                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $sql[$i + 1];
                    $i++;

                    continue;
                }

                if ($char === "'") {
                    $inString = false;
                }

                continue;
            }

            if ($char === "'") {
                $inString = true;
                $current .= $char;

                continue;
            }

            if ($char === '(') {
                if ($depth === 0) {
                    $depth = 1;
                    $current = '';
                    $currentRow = [];

                    continue;
                }

                $depth++;
                $current .= $char;

                continue;
            }

            if ($char === ')') {
                $depth--;

                if ($depth === 0) {
                    $currentRow[] = trim($current);
                    $rows[] = $currentRow;
                    $current = '';
                    $currentRow = [];

                    continue;
                }

                $current .= $char;

                continue;
            }

            if ($char === ',' && $depth === 1) {
                $currentRow[] = trim($current);
                $current = '';

                continue;
            }

            if ($depth >= 1) {
                $current .= $char;
            }
        }

        return $rows;
    }

    private static function quoteIdentifier(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    private static function toSqlLiteral(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $string = (string) $value;

        return "'".str_replace(
            ['\\', "\0", "\n", "\r", "'", '"', "\x1a"],
            ['\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z'],
            $string,
        )."'";
    }
}
