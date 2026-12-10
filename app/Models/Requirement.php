<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One thing a student must submit (Form 137, ID photo, ...). Documents point to it by `key`. */
class Requirement extends Model
{
    public $timestamps = false;

    protected $fillable = ['key', 'name', 'purpose', 'checklist', 'accepts', 'active', 'for_all', 'sort_order'];

    protected $casts = [
        'checklist' => 'array',
        'active' => 'boolean',
        'for_all' => 'boolean',
    ];
}
