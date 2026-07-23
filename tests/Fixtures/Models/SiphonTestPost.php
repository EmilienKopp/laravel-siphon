<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiphonTestPost extends Model
{
    protected $connection = 'siphon_source';
    protected $table      = 'siphon_posts';
    public    $timestamps = false;
    protected $guarded    = [];

    public function author(): BelongsTo
    {
        return $this->belongsTo(SiphonTestUser::class, 'user_id');
    }
}
