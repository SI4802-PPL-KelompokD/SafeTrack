<?php

use Database\Seeders\Pbi23SapSeeder;
use Illuminate\Support\Carbon;

/** Jam HTTP khusus SAP. TC-10 mengganti waktu untuk pengajuan lintas bulan. */
$prefix = getenv('XAMPP_TEST_TABLE_PREFIX');
if (PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'safetrack_dusk' || ! preg_match('/^(st27|st28|dusk)_[a-f0-9]{12}_$/D', (string) $prefix)) {
    throw new RuntimeException('Server ini hanya untuk tes PBI-23 dan PBI-24.');
}

require_once __DIR__.'/../vendor/autoload.php';
$clock = __DIR__.'/../storage/framework/testing/'.$prefix.'tc10';
$instant = is_file($clock) ? trim(file_get_contents($clock)) : Pbi23SapSeeder::DUSK_TIME_UTC;

return Carbon::withTestNow(Carbon::parse($instant, 'UTC'), static function (): mixed {
    return require __DIR__.'/../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
});
