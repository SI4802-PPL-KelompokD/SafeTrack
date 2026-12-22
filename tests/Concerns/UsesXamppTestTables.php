<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

trait UsesXamppTestTables
{
    /** Salin struktur dan data master tanpa menyalin akun atau aktivitas. Setiap pengujian memakai tabel sendiri di MySQL XAMPP. */
    private function createIsolatedXamppTables(): void
    {
        $prefix = DB::connection()->getTablePrefix();
        if (! app()->environment('testing') || config('database.default') !== 'mysql'
            || ! preg_match('/^(?:st(?:3|7|27|28)|dusk)_[a-f0-9]{12}_$/D', $prefix)
            || $prefix !== getenv('XAMPP_TEST_TABLE_PREFIX')
            || DB::scalar('SELECT DATABASE()') !== 'safetrack_dusk'
            || (int) DB::scalar('SELECT @@port') !== 3306
            || DB::scalar('SELECT @@datadir') !== '/Applications/XAMPP/xamppfiles/var/mysql/') {
            throw new RuntimeException('Gunakan skrip pengujian XAMPP sesuai PBI atau php artisan dusk untuk MySQL XAMPP.');
        }

        $created = [];
        $this->beforeApplicationDestroyed(function () use (&$created): void {
            Schema::withoutForeignKeyConstraints(function () use ($created): void {
                foreach ($created as $table) {
                    DB::statement("DROP TABLE IF EXISTS `{$table}`");
                }
            });
        });

        Schema::withoutForeignKeyConstraints(function () use ($prefix, &$created): void {
            $tables = DB::select("SELECT TABLE_NAME AS name FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'");
            foreach ($tables as $table) {
                $name = $table->name;
                if (! preg_match('/^[a-z0-9_]+$/D', $name) || preg_match('/^(?:st(?:3|7|27|28)|dusk)_/', $name)) {
                    continue;
                }
                $ddl = DB::selectOne("SHOW CREATE TABLE `{$name}`")->{'Create Table'};
                $ddl = preg_replace('/(CREATE TABLE|REFERENCES) `/', '$1 `'.$prefix, $ddl);
                $ddl = preg_replace_callback('/CONSTRAINT `([^`]+)`/', static fn (array $match): string => 'CONSTRAINT `'.$prefix.substr(hash('sha256', $name.$match[1]), 0, 32).'`', $ddl);
                DB::unprepared($ddl);
                $created[] = $prefix.$name;
            }
        });
        foreach (['company', 'roles', 'departments'] as $master) {
            if (in_array($prefix.$master, $created, true)) {
                DB::statement("INSERT INTO `{$prefix}{$master}` SELECT * FROM `{$master}`");
            }
        }
    }
}
