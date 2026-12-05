<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Applicant extends Model
{
    protected $fillable = ['user_id', 'ref', 'program', 'touched_at', 'cleared_at', 'reminded_at'];

    protected $casts = [
        'touched_at' => 'datetime',
        'cleared_at' => 'datetime',
        'reminded_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function documents()
    {
        return $this->hasMany(Document::class)->orderBy('id');
    }

    public function notices()
    {
        return $this->hasMany(Notice::class);
    }

    /** Records activity, which resets the "stalled 14+ days" clock. */
    public function bump(): void
    {
        $this->forceFill(['touched_at' => now()])->save();
    }
}
