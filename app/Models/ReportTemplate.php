<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReportTemplate extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'sections' => 'array',
            'is_default' => 'boolean',
        ];
    }
}