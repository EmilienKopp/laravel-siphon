<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;

class SiphonTestRole extends Model
{
    protected $connection = 'siphon_source';
    protected $table      = 'siphon_roles';
    public    $timestamps = false;
    protected $guarded    = [];
}
