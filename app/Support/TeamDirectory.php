<?php

namespace App\Support;

use App\Models\CricketMatch;
use App\Models\Team;

class TeamDirectory
{
    /**
     * Build the league team directory used by the Teams page and homepage.
     */
    public static function build(): array
    {
        $dbTeams = Team::query()->where('status', 1)->orderBy('sort_order')->orderBy('id')->get();

        if ($dbTeams->isEmpty()) {
            return [];
        }

        $allMatches = CricketMatch::query()->get();

        $teams = [];

        foreach ($dbTeams as $dbTeam) {
            $matches = $allMatches->filter(fn ($match) => self::teamInMatch($dbTeam, $match));

            $done = $matches->where('status', 'completed');
            $won = $done->filter(fn ($match) => self::didTeamWin((int) $dbTeam->id, $match))->count();

            $teams[$dbTeam->slug] = [
                'id' => $dbTeam->id,
                'slug' => $dbTeam->slug,
                'name' => $dbTeam->name,
                'display_name' => $dbTeam->display_name,
                'short_name' => $dbTeam->short_name,
                'logo' => $dbTeam->logo,
                'location' => $dbTeam->location ?: $matches->first()?->venue,
                'is_rcb' => $dbTeam->is_rcb,
                'owner_name' => $dbTeam->owner_name,
                'owner_designation' => $dbTeam->owner_designation,
                'owner_photo' => $dbTeam->owner_photo ? asset($dbTeam->owner_photo) : null,
                'owner_phone' => $dbTeam->owner_phone,
                'owner_email' => $dbTeam->owner_email,
                'played' => $done->count(),
                'won' => $won,
                'lost' => $done->count() - $won,
            ];
        }

        return $teams;
    }

    public static function teamInMatch(Team $team, CricketMatch $match): bool
    {
        $teamId = (int) $team->id;

        if ((int) $match->home_team_id === $teamId || (int) $match->opponent_team_id === $teamId) {
            return true;
        }

        return $match->opponent_team_id === null && $match->opponent_name === $team->name;
    }

    public static function didTeamWin(int $teamId, CricketMatch $match): bool
    {
        if ($match->winner_team_id) {
            return (int) $match->winner_team_id === $teamId;
        }

        if ($match->won === null) {
            return false;
        }

        if ((int) $match->home_team_id === $teamId) {
            return (bool) $match->won;
        }

        return ! $match->won;
    }
}
