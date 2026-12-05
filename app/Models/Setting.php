<?php

namespace App\Models;

use App\Support\Requirements;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    public $timestamps = false;
    public $incrementing = false;
    protected $primaryKey = 'key';
    protected $keyType = 'string';
    protected $fillable = ['key', 'value'];

    public static function deadlineValue(): string
    {
        return static::firstOrCreate(['key' => 'deadline'], ['value' => config('pup.deadline')])->value;
    }

    public static function deadline(): Carbon
    {
        return Requirements::deadline(static::deadlineValue());
    }

    public static function setDeadline(string $value): void
    {
        static::updateOrCreate(['key' => 'deadline'], ['value' => $value]);
    }
}
