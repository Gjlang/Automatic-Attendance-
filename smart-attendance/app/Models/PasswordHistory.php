<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Hashes of earlier passwords, so the last N cannot be reused. */
class PasswordHistory extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['password_hash'];
}
