<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MatchLiveBall extends Model
{
    protected $guarded = [];

    protected $casts = ['is_wicket' => 'boolean'];
}
