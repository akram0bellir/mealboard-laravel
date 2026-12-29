<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the tables added after the first release, so a deploy needs no manual SQL step.
 *
 * Each entry is "table that must exist" => "file in database/sql that creates it". The files only use
 * CREATE TABLE IF NOT EXISTS, so running one twice changes nothing and no data is ever touched.
 *
 * It is cheap: once everything exists a marker file is written and later requests only test that the file exists.
 * If it cannot create a table (for example the database user may not create tables) it logs once, waits an hour
 * and goes on without the new tables, exactly as before: it never stops a page from loading.
 */
class SchemaUpgrade
{
    /** @var array<string, string> */
    private const TABLES = [
        'announcements' => '2026-12-03-announcements.sql',
        'announcement_acks' => '2026-12-03-announcements.sql',
        'seat_pool' => '2026-12-10-seat-pool.sql',
    ];

    private const RETRY_AFTER = 3600; // seconds to wait after a failed attempt

    public static function ensure(): void
    {
        $done = storage_path('framework/schema-upgrade.done');
        $failed = storage_path('framework/schema-upgrade.failed');

        if (is_file($done)) {
            return;
        }
        if (is_file($failed) && time() - (int) @filemtime($failed) < self::RETRY_AFTER) {
            return;
        }

        try {
            $files = [];
            foreach (self::TABLES as $table => $file) {
                if (!Schema::hasTable($table)) {
                    $files[$file] = true;
                }
            }
            foreach (array_keys($files) as $file) {
                self::run($file);
            }
            foreach (array_keys(self::TABLES) as $table) {
                if (!Schema::hasTable($table)) {
                    throw new \RuntimeException("table {$table} is still missing after running its SQL file");
                }
            }
            @file_put_contents($done, date('c') . ' ' . implode(',', array_keys($files)) . "\n");
            @unlink($failed);
            if ($files) {
                Log::info('Schema upgrade: ran ' . implode(', ', array_keys($files)));
            }
        } catch (\Throwable $e) {
            @file_put_contents($failed, date('c') . ' ' . $e->getMessage() . "\n");
            Log::warning('Schema upgrade skipped: ' . $e->getMessage());
        }
    }

    private static function run(string $file): void
    {
        $path = base_path('database/sql/' . $file);
        if (!is_file($path)) {
            throw new \RuntimeException("database/sql/{$file} was not uploaded");
        }
        // One statement at a time: drop "-- comment" lines, then split on a ";" that ends a line.
        $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($path));
        foreach (preg_split('/;\s*(?:\r?\n|$)/', (string) $sql) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                DB::unprepared($statement);
            }
        }
    }
}
