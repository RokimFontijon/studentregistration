<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['actor_role', 'actor_name', 'applicant_id', 'ref', 'message'];

    /** $actor is any object or array with role and name (a User, or the SYSTEM actor). */
    public static function record($actor, ?Applicant $a, string $message): self
    {
        return static::create([
            'actor_role' => is_array($actor) ? $actor['role'] : $actor->role,
            'actor_name' => is_array($actor) ? $actor['name'] : $actor->name,
            'applicant_id' => $a?->id,
            'ref' => $a?->ref,
            'message' => $message,
        ]);
    }
}
