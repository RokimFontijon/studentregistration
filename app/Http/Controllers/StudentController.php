<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Requirement;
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
        $a = $request->user()->applicant()->with('user')->first();
        Requirements::syncDocuments($a);
        $dto = Requirements::applicantDto($a, $a->documents()->get(), Setting::deadline());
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
        $a = $request->user()->applicant()->with('user')->first();
        Requirements::syncDocuments($a);
        $before = in_array($type, Requirements::activeKeys(), true) ? $a->documents()->where('type', $type)->first() : null;
        if (!$before) {
            return Api::fail(404, 'Unknown document.');
        }
        if ($before->status === 'verified') {
            return Api::fail(409, 'This document is already verified and cannot be replaced.');
        }

        $file = $request->file('file');
        $imageOnly = (Requirements::spec($type)['accepts'] ?? 'any') === 'image';
        $mime = $this->checkFile($file, $imageOnly);
        if (!is_string($mime)) {
            return $mime;
        }
        [$original, $stored] = $this->storeFile($file);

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

    /** Returns the file's real type, or an error response. */
    private function checkFile($file, bool $imageOnly)
    {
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
        if (!$mime || ($imageOnly && $mime === 'application/pdf')) {
            return Api::fail(400, $imageOnly ? 'This requirement needs a JPG or PNG image.' : 'Upload a PDF, JPG or PNG file.');
        }
        return $mime;
    }

    /** Saves the upload under a random name. Returns [clean original name, stored name]. */
    private function storeFile($file): array
    {
        $original = substr(preg_replace('/[^\w.\- ()]/', '_', basename((string) $file->getClientOriginalName() ?: 'upload')), 0, 120);
        $stored = Str::random(32);
        Storage::disk('local')->putFileAs(Files::DIR, $file, $stored);
        return [$original, $stored];
    }

    /** "Add other document": the student uploads something nobody asked for yet. It is optional and goes to the review queue. */
    public function storeOther(Request $request)
    {
        $a = $request->user()->applicant()->with('user')->first();
        $name = is_string($request->input('name')) ? trim($request->input('name')) : '';
        $note = is_string($request->input('note')) ? trim($request->input('note')) : '';
        if (mb_strlen($name) < 3 || mb_strlen($name) > 80) {
            return Api::fail(400, 'Enter what this document is (3 to 80 characters).');
        }
        if (mb_strlen($note) > 300) {
            return Api::fail(400, 'Keep the note under 300 characters.');
        }
        $count = Requirement::where('kind', 'student')->where('applicant_id', $a->id)->where('active', true)->count();
        if ($count >= Requirements::MAX_STUDENT_ADDED) {
            return Api::fail(409, 'You can add up to ' . Requirements::MAX_STUDENT_ADDED . ' other documents. Remove one first.');
        }
        $file = $request->file('file');
        $mime = $this->checkFile($file, false);
        if (!is_string($mime)) {
            return $mime;
        }
        [$original, $stored] = $this->storeFile($file);

        DB::transaction(function () use ($a, $name, $note, $original, $stored, $mime, $file) {
            $r = Requirement::create([
                'key' => 'own-' . Str::lower(Str::random(10)), 'name' => $name, 'purpose' => $note,
                'checklist' => Requirements::STUDENT_CHECKLIST, 'accepts' => 'any', 'active' => true,
                'for_all' => false, 'applicant_id' => $a->id, 'kind' => 'student', 'required' => false,
                'sort_order' => 2000, 'created_at' => now(),
            ]);
            Requirements::flush();
            Document::create([
                'applicant_id' => $a->id, 'type' => $r->key, 'status' => 'submitted',
                'original_name' => $original, 'stored_name' => $stored, 'mime' => $mime, 'size' => $file->getSize(),
                'submitted_at' => now(),
            ]);
            $a->bump();
            AuditLog::record(['role' => 'student', 'name' => $a->user->name], $a, "Added other document: {$name}");
        });
        return response()->json(['ok' => true], 201);
    }

    /** Student removes a file they uploaded by mistake (works from any device, it is tied to the account). */
    public function destroy(Request $request, string $type)
    {
        $a = $request->user()->applicant()->with('user')->first();
        $out = DB::transaction(function () use ($a, $type) {
            $d = $a->documents()->where('type', $type)->lockForUpdate()->first();
            if (!$d) {
                return ['notFound' => true];
            }
            if ($d->status === 'verified') {
                return ['verified' => true];
            }
            $own = (Requirements::spec($type)['kind'] ?? 'main') === 'student';
            if ($d->status === 'missing' && !$own) {
                return ['empty' => true];
            }
            $stored = $d->stored_name;
            if ($own) {
                // Something the student added themselves: remove the whole entry, not just the file.
                $label = Requirements::docName($type);
                $d->delete();
                Requirement::where('key', $type)->where('applicant_id', $a->id)->delete();
                Requirements::flush();
                $a->bump();
                AuditLog::record(['role' => 'student', 'name' => $a->user->name], $a, 'Removed other document ' . $label);
                return ['stored' => $stored];
            }
            $d->update([
                'status' => 'missing', 'original_name' => null, 'stored_name' => null, 'mime' => null, 'size' => null,
                'submitted_at' => null, 'reviewed_at' => null, 'reviewed_by' => null, 'remarks' => null,
            ]);
            $a->bump();
            AuditLog::record(['role' => 'student', 'name' => $a->user->name], $a, 'Removed their uploaded file for ' . Requirements::docName($type));
            return ['stored' => $stored];
        });

        if (!empty($out['notFound'])) {
            return Api::fail(404, 'Unknown document.');
        }
        if (!empty($out['verified'])) {
            return Api::fail(409, 'This document is already verified and cannot be removed. Ask the registrar if something is wrong.');
        }
        if (!empty($out['empty'])) {
            return Api::fail(409, 'There is no file to remove.');
        }
        Files::remove($out['stored']);
        return response()->json(['ok' => true]);
    }

    public function myFile(Request $request, string $type)
    {
        $d = $request->user()->applicant->documents()->where('type', $type)->first();
        return Files::respond($request, $d);
    }
}
