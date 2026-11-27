<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TeamApplication extends Model
{
    protected $fillable = [
        'team_name',
        'short_name',
        'captain_name',
        'phone',
        'email',
        'village',
        'district_id',
        'thana_id',
        'player_count',
        'color',
        'logo',
        'message',
        'status',
    ];

    protected $casts = [
        'player_count' => 'integer',
    ];

    public function district()
    {
        return $this->belongsTo(Location::class, 'district_id');
    }

    public function thana()
    {
        return $this->belongsTo(Location::class, 'thana_id');
    }
}
