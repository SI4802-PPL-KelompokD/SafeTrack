<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HazardAuditWriteException extends Exception
{
    public function render(Request $request): Response
    {
        $message = 'Aktivitas laporan bahaya gagal disimpan. Silakan coba lagi.';

        return $request->expectsJson()
            ? response()->json(['message' => $message], 500)
            : response($message, 500);
    }
}
