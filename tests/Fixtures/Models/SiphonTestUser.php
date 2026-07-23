<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SiphonTestUser extends Model
{
    protected $connection = 'siphon_source';
    protected $table      = 'siphon_users';
    public    $timestamps = false;
    protected $guarded    = [];

    public function posts(): HasMany
    {
        return $this->hasMany(SiphonTestPost::class, 'user_id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(SiphonTestRole::class, 'siphon_user_role', 'user_id', 'role_id');
    }
}
