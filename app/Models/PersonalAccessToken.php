<?php

namespace App\Models;

class PersonalAccessToken extends \Laravel\Sanctum\PersonalAccessToken
{
    protected $casts = [
        'abilities' => 'json',
        'allowed_origins' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
