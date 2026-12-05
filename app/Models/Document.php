<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Document extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'applicant_id', 'type', 'status', 'original_name', 'stored_name', 'mime', 'size',
        'submitted_at', 'reviewed_at', 'reviewed_by', 'remarks',
    ];

    protected $casts = ['submitted_at' => 'datetime', 'reviewed_at' => 'datetime'];

    public function applicant()
    {
        return $this->belongsTo(Applicant::class);
    }
}
