<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CricketMatch extends Model
{
    protected $table = 'matches';

    protected $fillable = [
        'match_number',
        'match_name',
        'match_time',
        'match_info',
        'tournament_id',
        'home_team_id',
        'opponent_team_id',
        'opponent_name',
        'opponent_name_bn',
        'opponent_short_name',
        'opponent_logo',
        'venue',
        'match_date',
        'status',
        'format',
        'rcb_score',
        'rcb_overs',
        'rcb_extras',
        'opponent_score',
        'opponent_overs',
        'opponent_extras',
        'result_text',
        'won',
        'toss_winner_id',
        'toss_elected',
        'winner_team_id',
        'player_of_match_id',
    ];

    protected $casts = [
        'match_date' => 'datetime',
        'won' => 'boolean',
    ];

    public function tournament()
    {
        return $this->belongsTo(Tournament::class);
    }

    public function homeTeam()
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    public function opponentTeam()
    {
        return $this->belongsTo(Team::class, 'opponent_team_id');
    }

    /** URL friendly match name, e.g. "Match-1-Doha-Warriors-vs-Durban-Super-Jayants". */
    public static function slugify(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', $text), '-');
    }

    public function getPublicSlugAttribute(): string
    {
        $slug = self::slugify($this->match_name ?: ('Match ' . $this->match_number));

        return $slug !== '' ? $slug : (string) $this->id;
    }

    /** Public URLs use the match name; plain numeric ids (old links, admin) keep working. */
    public function resolveRouteBinding($value, $field = null)
    {
        if ($field !== null || ctype_digit((string) $value)) {
            return $this->where($field ?? $this->getRouteKeyName(), $value)->first();
        }

        $needle = mb_strtolower(self::slugify((string) $value));

        return static::query()
            ->get(['id', 'match_name', 'match_number'])
            ->first(fn ($m) => mb_strtolower($m->public_slug) === $needle)
            ?->fresh();
    }

    public function getDisplayHomeNameAttribute(): string
    {
        return $this->homeTeam?->display_name ?: 'Real Challenger Boys';
    }

    public function getHomeNameAttribute(): string
    {
        return $this->homeTeam?->name ?: 'Real Challenger Boys';
    }

    public function getHomeTeamSlugAttribute(): string
    {
        return $this->homeTeam?->slug ?: 'real-challenger-boys';
    }

    public function getHomeLogoUrlAttribute(): ?string
    {
        if ($logo = $this->homeTeam?->logo_url) {
            return $logo;
        }

        return $this->rcb_logo_url;
    }

    public function squad()
    {
        return $this->belongsToMany(Player::class, 'match_squad', 'match_id', 'player_id')->withTimestamps();
    }

    public function stats()
    {
        return $this->hasMany(MatchPlayerStat::class, 'match_id')->orderBy('sort_order')->orderBy('id');
    }

    public function fow()
    {
        return $this->hasMany(MatchFallOfWicket::class, 'match_id')->orderBy('sort_order')->orderBy('id');
    }

    public function commentary()
    {
        return $this->hasMany(MatchCommentary::class, 'match_id')->orderBy('sort_order')->orderBy('id');
    }

    public function tossWinner()
    {
        return $this->belongsTo(Team::class, 'toss_winner_id');
    }

    public function playerOfMatch()
    {
        return $this->belongsTo(Player::class, 'player_of_match_id');
    }

    public function matchExtras()
    {
        return $this->hasMany(MatchExtra::class, 'match_id');
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', 'completed')->orderByDesc('match_number')->orderByDesc('match_date');
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('status', 'upcoming')->orderBy('match_date')->orderBy('match_number');
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', 'live')->orderBy('match_date')->orderBy('match_number');
    }

    public function getDisplayOpponentNameAttribute(): string
    {
        return app()->getLocale() === 'bn' && $this->opponent_name_bn ? $this->opponent_name_bn : $this->opponent_name;
    }

    public function getOpponentLogoUrlAttribute(): ?string
    {
        $teamLogo = $this->opponentTeam?->logo_url;

        if ($teamLogo) {
            return $teamLogo;
        }

        return $this->opponent_logo ? asset($this->opponent_logo) : null;
    }

    public function getRcbLogoUrlAttribute(): string
    {
        static $logo = null;

        if ($logo === null) {
            $logo = (string) (Team::where('is_rcb', 1)->value('logo') ?? '');
        }

        return $logo !== '' ? asset($logo) : asset('images/teams/real-challenger-boys.webp');
    }

    public function getResultLabelAttribute(): string
    {
        if ($this->status !== 'completed') {
            return 'Upcoming';
        }

        return $this->result_text ?: 'Result pending';
    }
}
