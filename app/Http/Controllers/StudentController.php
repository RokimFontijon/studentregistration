<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Setting;
use App\Support\Api;
use App\Support\Files;
use App\Support\Requirements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class StudentController extends Controller
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    public function application(Request $request)
    {
        $a = $request->user()->applicant()->with(['user', 'documents'])->first();
        $dto = Requirements::applicantDto($a, $a->documents, Setting::deadline());
        $dto['deadline'] = Setting::deadlineValue();
        $dto['clearance'] = $a->cleared_at ? ['number' => 'CS-' . $a->ref, 'issuedAt' => Requirements::ms($a->cleared_at)] : null;
        $dto['notices'] = $a->notices()->orderByDesc('id')->limit(20)->get()->map(fn ($n) => [
            'id' => $n->id, 'message' => $n->message,
            'createdAt' => Requirements::ms($n->created_at), 'readAt' => Requirements::ms($n->read_at),
        ])->all();
        return response()->json($dto);
    }

    public function readNotices(Request $request)
    {
        $request->user()->applicant->notices()->whereNull('read_at')->update(['read_at' => now()]);
        return response()->json(['ok' => true]);
    }

    public function upload(Request $request, string $type)
    {
        if (!in_array($type, Requirements::typeKeys(), true)) {
            return Api::fail(404, 'Unknown document.');
        }
        $a = $request->user()->applicant()->with('user')->first();
        $before = $a->documents()->where('type', $type)->first();
        if ($before->status === 'verified') {
            return Api::fail(409, 'This document is already verified and cannot be replaced.');
        }

        $file = $request->file('file');
        if (!$file) {
            return Api::fail(400, 'Choose a file to upload.');
        }
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($file->isValid() && $file->getSize() > self::MAX_BYTES)) {
            return Api::fail(413, 'That file is over 5 MB. Choose a smaller scan.');
        }
        if (!$file->isValid()) {
            return Api::fail(400, 'Upload failed. Try again.');
        }
        $mime = Files::sniff($file->getRealPath());
        if (!$mime) {
            return Api::fail(400, 'Upload a PDF, JPG or PNG file.');
        }

        $original = substr(preg_replace('/[^\w.\- ()]/', '_', basename((string) $file->getClientOriginalName() ?: 'upload')), 0, 120);
        $stored = Str::random(32);
        Storage::disk('local')->putFileAs(Files::DIR, $file, $stored);

        $oldStored = null;
        $result = DB::transaction(function () use ($a, $type, $original, $stored, $mime, $file, &$oldStored) {
            $d = $a->documents()->where('type', $type)->lockForUpdate()->first();
            if ($d->status === 'verified') {
                return 'verified';
            }
            $oldStored = $d->stored_name;
            $wasReturned = $d->status === 'returned';
            $d->update([
                'status' => 'submitted', 'original_name' => $original, 'stored_name' => $stored,
                'mime' => $mime, 'size' => $file->getSize(),
                'submitted_at' => now(), 'reviewed_at' => null, 'reviewed_by' => null, 'remarks' => null,
            ]);
            $a->bump();
            AuditLog::record(['role' => 'student', 'name' => $a->user->name], $a,
                ($wasReturned ? 'Uploaded corrected copy of ' : 'Uploaded ') . Requirements::docName($type));
            return 'ok';
        });

        if ($result === 'verified') {
            Files::remove($stored);
            return Api::fail(409, 'This document is already verified and cannot be replaced.');
        }
        Files::remove($oldStored);
        return response()->json(['ok' => true]);
    }

    public function myFile(Request $request, string $type)
    {
        $d = $request->user()->applicant->documents()->where('type', $type)->first();
        return Files::respond($request, $d);
    }
}
