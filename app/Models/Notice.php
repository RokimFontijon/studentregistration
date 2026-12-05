<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Notice extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['applicant_id', 'message', 'read_at'];

    protected $casts = ['read_at' => 'datetime'];

    /** Email or SMS would be added here, next to the in-app notice. */
    public static function send(int $applicantId, string $message): self
    {
        return static::create(['applicant_id' => $applicantId, 'message' => $message]);
    }
}
