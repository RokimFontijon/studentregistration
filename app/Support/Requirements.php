<?php

namespace App\Support;

use App\Models\Applicant;
use App\Models\Document;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Business rules taken from the system flowchart: document types, checklists,
 * at-risk and status rules, and the JSON shapes sent to the frontend.
 */
class Requirements
{
    public const DAY = 86400;
    public const STALL_DAYS = 14;       // "stalled 14+ days"
    public const DEADLINE_WINDOW = 7;   // "near deadline"

    public const PROGRAMS = [
        'BS Information Technology',
        'BS Business Administration',
        'BS Entrepreneurship',
        'Bachelor of Elementary Education',
    ];

    public const DOC_TYPES = [
        ['type' => 'form137', 'name' => 'Form 137', 'purpose' => 'Verifies the student’s academic history',
            'checklist' => ['Learner’s name matches the PSA birth certificate', 'Grades are complete for every school year', 'Registrar’s signature and school seal are present']],
        ['type' => 'psa', 'name' => 'PSA Birth Certificate', 'purpose' => 'Verifies identity, date of birth and personal details',
            'checklist' => ['Name and birth date are clear and readable', 'Printed on PSA security paper', 'Details match what the student registered']],
        ['type' => 'goodmoral', 'name' => 'Good Moral Certificate', 'purpose' => 'Documents the student’s conduct at their previous school',
            'checklist' => ['Issued by the student’s previous school', 'Signed by the school head or guidance counselor', 'Issue date is within the current school year']],
        ['type' => 'medical', 'name' => 'Medical Certificate', 'purpose' => 'Provides the health documentation required by the school',
            'checklist' => ['Issued and signed by a licensed physician', 'States the student is fit for school', 'Issued within the last 6 months']],
    ];

    public static function typeKeys(): array
    {
        return array_column(self::DOC_TYPES, 'type');
    }

    public static function spec(string $type): ?array
    {
        foreach (self::DOC_TYPES as $s) {
            if ($s['type'] === $type) {
                return $s;
            }
        }
        return null;
    }

    public static function docName(string $type): string
    {
        return self::spec($type)['name'] ?? $type;
    }

    /** A date-only deadline ("2026-11-30") ends at 23:59 Philippine time. */
    public static function deadline(string $value): Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return Carbon::parse($value . ' 23:59:00', 'Asia/Manila');
        }
        return Carbon::parse($value);
    }

    public static function validDate(string $value): bool
    {
        return (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** Flowchart: "Missing docs near deadline or stalled 14+ days?" -> At risk */
    public static function riskReasons(Applicant $a, Collection $docs, Carbon $deadline, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        if ($a->cleared_at) {
            return [];
        }
        $reasons = [];
        $idle = (int) floor(($now->getTimestamp() - $a->touched_at->getTimestamp()) / self::DAY);
        if ($idle >= self::STALL_DAYS) {
            $reasons[] = "No activity for {$idle} days";
        }
        $need = $docs->filter(fn ($d) => in_array($d->status, ['missing', 'returned'], true))->count();
        $left = (int) ceil(($deadline->getTimestamp() - $now->getTimestamp()) / self::DAY);
        if ($need && $left <= self::DEADLINE_WINDOW) {
            $word = $need > 1 ? 'documents' : 'document';
            $when = $left < 0 ? 'passed' : 'in ' . $left . ($left === 1 ? ' day' : ' days');
            $reasons[] = "{$need} {$word} still needed, deadline {$when}";
        }
        return $reasons;
    }

    public static function overallStatus(Applicant $a, Collection $docs): array
    {
        if ($a->cleared_at) {
            return ['label' => 'Cleared for enrollment', 'tone' => 'ok'];
        }
        $st = $docs->pluck('status')->all();
        if (in_array('returned', $st, true)) {
            return ['label' => 'Waiting on student', 'tone' => 'bad'];
        }
        if (in_array('submitted', $st, true)) {
            return ['label' => 'Under review', 'tone' => 'info'];
        }
        return ['label' => 'Documents needed', 'tone' => 'idle'];
    }

    /** The frontend works in epoch milliseconds. */
    public static function ms(?Carbon $c): ?int
    {
        return $c ? $c->getTimestamp() * 1000 : null;
    }

    public static function docDto(Document $d): array
    {
        return [
            'id' => $d->id, 'type' => $d->type, 'name' => self::docName($d->type), 'status' => $d->status,
            'fileName' => $d->original_name, 'size' => $d->size,
            'submittedAt' => self::ms($d->submitted_at), 'reviewedAt' => self::ms($d->reviewed_at),
            'remarks' => $d->status === 'returned' ? $d->remarks : null,
        ];
    }

    public static function applicantDto(Applicant $a, Collection $docs, Carbon $deadline): array
    {
        $docs = $docs->sortBy('id')->values();
        return [
            'id' => $a->id, 'ref' => $a->ref, 'name' => $a->user->name, 'email' => $a->user->email, 'program' => $a->program,
            'createdAt' => self::ms($a->created_at), 'touchedAt' => self::ms($a->touched_at),
            'clearedAt' => self::ms($a->cleared_at), 'remindedAt' => self::ms($a->reminded_at),
            'documents' => $docs->map(fn ($d) => self::docDto($d))->all(),
            'verified' => $docs->where('status', 'verified')->count(),
            'status' => self::overallStatus($a, $docs),
            'risk' => self::riskReasons($a, $docs, $deadline),
        ];
    }
}
