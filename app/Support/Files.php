<?php

namespace App\Support;

use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class Files
{
    public const DIR = 'uploads';

    /** Checks the real file signature, not the file name. */
    public static function sniff(string $path): ?string
    {
        $h = fopen($path, 'rb');
        $b = $h ? (string) fread($h, 8) : '';
        if ($h) {
            fclose($h);
        }
        if (str_starts_with($b, '%PDF')) {
            return 'application/pdf';
        }
        if (strlen($b) >= 3 && $b[0] === "\xFF" && $b[1] === "\xD8" && $b[2] === "\xFF") {
            return 'image/jpeg';
        }
        if (str_starts_with($b, "\x89PNG")) {
            return 'image/png';
        }
        return null;
    }

    public static function remove(?string $stored): void
    {
        if ($stored) {
            Storage::disk('local')->delete(self::DIR . '/' . $stored);
        }
    }

    public static function respond(Request $request, ?Document $d)
    {
        if (!$d || !$d->stored_name) {
            return Api::fail(404, 'No file uploaded.');
        }
        $disk = Storage::disk('local');
        $rel = self::DIR . '/' . $d->stored_name;
        if (!$disk->exists($rel)) {
            return Api::fail(404, 'File not found.');
        }
        $download = $request->query('download') === '1';
        return response()->file($disk->path($rel), [
            'Content-Type' => $d->mime,
            'Content-Disposition' => ($download ? 'attachment' : 'inline') . "; filename*=UTF-8''" . rawurlencode($d->original_name ?: 'document'),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
