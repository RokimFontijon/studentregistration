<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

class Api
{
    /** Every error the frontend sees has the shape {"error": "message"}. */
    public static function fail(int $status, string $message): JsonResponse
    {
        return response()->json(['error' => $message], $status);
    }
}
