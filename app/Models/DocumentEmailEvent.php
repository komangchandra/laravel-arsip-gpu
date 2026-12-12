<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentEmailEvent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'sent_at' => 'datetime'];
    }
}
