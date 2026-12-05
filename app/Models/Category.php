<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    protected $fillable = [
        'name',
        'description',
    ];

    public function documents()
    {
        return $this->hasMany(Document::class);
    }

    public function scopeAccessibleTo(Builder $query, User $user): Builder
    {
        return $query->when($user->isKmp(), fn (Builder $query) => $query->whereRaw('LOWER(name) LIKE ?', ['%kmp%']));
    }

    public function isAccessibleTo(User $user): bool
    {
        return ! $user->isKmp() || stripos($this->name, 'KMP') !== false;
    }
}
