<?php

namespace Rankast\Connector\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    protected $guarded = [];

    public function scopeRedazione($query)
    {
        return $query->where('is_editor', true);
    }
}
