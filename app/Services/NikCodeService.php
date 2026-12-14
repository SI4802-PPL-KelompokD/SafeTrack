<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class NikCodeService
{
    public const EMPLOYEE_PATTERN = '/\AEMP-(?:00[1-9]|0[1-9][0-9]|[1-9][0-9]{2,})\z/';

    public function next(string $prefix): string
    {
        if (! in_array($prefix, ['EMP', 'ADMIN'], true)) {
            throw new InvalidArgumentException('Prefix NIK tidak valid.');
        }

        return DB::transaction(function () use ($prefix): string {
            DB::table('nik_sequences')->insertOrIgnore(['prefix' => $prefix, 'last_number' => 0]);
            $sequence = DB::table('nik_sequences')->where('prefix', $prefix)->lockForUpdate()->first();
            $number = (int) $sequence->last_number;
            do {
                if ($number >= PHP_INT_MAX - 1) {
                    throw new RuntimeException('Nomor NIK sudah mencapai batas kapasitas.');
                }
                $number++;
                $code = $prefix.'-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
            } while (DB::table('nik')->where('nik', $code)->orWhere('legacy_nik', $code)->exists());

            DB::table('nik_sequences')->where('prefix', $prefix)->update(['last_number' => $number]);

            return $code;
        }, 3);
    }
}
