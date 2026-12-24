<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    public static function get(string $name, mixed $default = null): mixed
    {
        $record = Cache::rememberForever(
            "setting:{$name}",
            fn () => ['found' => ($row = static::where('name', $name)->first()) !== null, 'value' => $row?->value]
        );

        return $record['found'] ? $record['value'] : $default;
    }

    public static function put(string $name, mixed $value): void
    {
        static::updateOrCreate(['name' => $name], ['value' => $value]);
        Cache::forget("setting:{$name}");
    }
}