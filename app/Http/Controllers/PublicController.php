<?php

namespace App\Http\Controllers;

use App\Models\Applicant;
use App\Models\Setting;
use App\Support\Api;
use App\Support\Requirements;

class PublicController extends Controller
{
    public function health()
    {
        return response()->json(['ok' => true]);
    }

    public function config()
    {
        return response()->json([
            'programs' => Requirements::PROGRAMS,
            'documents' => Requirements::types(),
            'deadline' => Setting::deadlineValue(),
        ]);
    }

    // Status only: no names, emails, files or remarks.
    public function track(string $ref)
    {
        $ref = strtoupper(trim($ref));
        $a = preg_match('/^PUPC-\d{2}-\d{4}$/', $ref) ? Applicant::where('ref', $ref)->first() : null;
        if (!$a) {
            return Api::fail(404, 'No application found for that code. Check the code and try again.');
        }
        Requirements::syncDocuments($a);
        $docs = Requirements::applicableDocs($a->documents()->get());
        return response()->json([
            'ref' => $a->ref,
            'status' => Requirements::overallStatus($a, $docs),
            'updatedAt' => Requirements::ms($a->touched_at),
            'cleared' => (bool) $a->cleared_at,
            'documents' => $docs->map(fn ($d) => [
                'type' => $d->type, 'name' => Requirements::docName($d->type), 'status' => $d->status,
                'required' => Requirements::spec($d->type)['required'] ?? true,
            ])->all(),
        ]);
    }
}
