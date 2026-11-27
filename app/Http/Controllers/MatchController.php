<?php

namespace App\Http\Controllers;

use App\Models\CricketMatch;
use App\Models\MatchPlayerStat;
use App\Models\Player;
use Illuminate\Http\Request;

class MatchController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status', 'all');

        $query = CricketMatch::query()->with(['homeTeam', 'opponentTeam']);

        // Live matches are always pinned on top (highlighted) and never repeated in the normal list.
        $liveMatches = in_array($status, ['all', 'live'], true)
            ? CricketMatch::with(['homeTeam', 'opponentTeam'])->live()->get()
            : collect();

        if ($status === 'completed') {
            $query->completed();
        } elseif ($status === 'upcoming') {
            $query->upcoming();
        } elseif ($status === 'live') {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('status', '!=', 'live')->orderBy('match_date')->orderBy('match_number');
        }

        return view('frontend.fixtures', [
            'status' => $status,
            'liveMatches' => $liveMatches,
            'matches' => $query->paginate(9)->withQueryString(),
        ]);
    }

    public function show(Request $request, CricketMatch $match)
    {
        // old numeric links (/scoreboard/84) -> canonical name based URL
        if (ctype_digit((string) $request->segment(2))) {
            $url = route('scoreboard.show', $match->public_slug);
            if ($request->getQueryString()) {
                $url .= '?' . $request->getQueryString();
            }

            return redirect($url, 301);
        }

        $match->loadMissing(['homeTeam', 'opponentTeam']);

        return view('frontend.scoreboard.show', [
            'match' => $match,
            'scorecard' => $this->buildScorecard($match),
        ]);
    }

    private function parseScore(?string $score): array
    {
        if (!$score || $score === '-') {
            return [0, 0];
        }

        $parts = explode('-', $score, 2);

        return [(int) $parts[0], (int) ($parts[1] ?? 0)];
    }

    private function buildScorecard(CricketMatch $match): array
    {
        $homeTeamId = (int) $match->home_team_id;
        $opponentTeamId = (int) $match->opponent_team_id;

        $squadPlayers = $match->squad()->orderBy('players.id')->get();

        if ($squadPlayers->isEmpty()) {
            $squadPlayers = Player::query()
                ->whereIn('team_id', array_filter([$homeTeamId, $opponentTeamId]))
                ->where('status', 1)
                ->where('frontend_show', 1)
                ->orderBy('id')
                ->get();
        }

        $stored = $match->stats()->get();

        $bowlerFielderIds = $stored->pluck('bowler_id')
            ->merge($stored->pluck('fielder_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $playerNames = $bowlerFielderIds
            ? Player::whereIn('id', $bowlerFielderIds)->pluck('name', 'id')->all()
            : [];

        $rcbPlayers = $squadPlayers->filter(function ($p) use ($homeTeamId, $opponentTeamId) {
            return $homeTeamId > 0
                ? (int) $p->team_id === $homeTeamId
                : (int) $p->team_id !== $opponentTeamId;
        })->values();

        $oppPlayers = $squadPlayers->filter(function ($p) use ($homeTeamId, $opponentTeamId) {
            return $homeTeamId > 0
                ? (int) $p->team_id !== $homeTeamId
                : (int) $p->team_id === $opponentTeamId;
        })->values();

        $innings = [];
        foreach (['rcb', 'opponent'] as $side) {
            $sideBat = $stored->where('side', $side)->where('stat_type', 'batting')->values();
            $sideBowl = $stored->where('side', $side)->where('stat_type', 'bowling')->values();

            if ($sideBat->isEmpty() && $sideBowl->isEmpty()) {
                $innings[$side] = null;
                continue;
            }

            $innings[$side] = $this->inningsFromStats(
                $sideBat,
                $sideBowl,
                $side === 'rcb' ? $match->rcb_score : $match->opponent_score,
                $side === 'rcb' ? $match->rcb_overs : $match->opponent_overs,
                $side === 'rcb' ? $match->rcb_extras : $match->opponent_extras,
                $match->matchExtras->firstWhere('side', $side),
                $match->fow->where('side', $side)->sortBy('sort_order')->values(),
                $side === 'rcb' ? $rcbPlayers : $oppPlayers,
                $playerNames
            );
        }

        $squads = [
            'rcb' => $this->buildSquad($rcbPlayers),
            'opponent' => $this->buildSquad($oppPlayers),
        ];

        return [
            'rcb' => $innings['rcb'],
            'opponent' => $innings['opponent'],
            'squads' => $squads,
            'commentary' => $match->commentary->sortBy('sort_order')->values()->map(fn ($c) => [
                'side' => $c->side === 'opponent' ? 'opponent' : 'rcb',
                'over' => (string) $c->over_number,
                'score' => (string) $c->score_at,
                'ball' => (string) $c->ball_number,
                'runs' => (string) $c->ball_per_run,
                'description' => (string) $c->description,
            ])->all(),
            'flags' => [
                'info' => trim((string) $match->match_info) !== '',
                'result' => $match->winner_team_id !== null
                    || filled($match->result_text)
                    || (filled($match->rcb_score) && filled($match->opponent_score)),
                'scorecard' => $stored->isNotEmpty(),
                'squad' => $squadPlayers->isNotEmpty(),
                'commentary' => $match->commentary()->exists(),
            ],
        ];
    }

    private function inningsFromStats($batRows, $bowlRows, ?string $score, ?string $overs, ?int $extrasColumn, $extrasRow, $fowRows, $squadPlayers = null, array $playerNames = []): array
    {
        [$teamRuns, $teamWickets] = $this->parseScore($score);

        $batting = [];
        $didNotBat = [];

        foreach ($batRows as $row) {
            $name = $row->player?->name ?: $row->name;
            $runs = (int) $row->runs;
            $balls = (int) $row->balls;
            $dismissal = trim((string) $row->dismissal) ?: 'not out';

            if (mb_strtolower($dismissal) === 'did not bat') {
                $didNotBat[$row->player_id ? 'p:' . $row->player_id : 'n:' . $name] = [
                    'id' => $row->player_id,
                    'name' => $name,
                ];

                continue;
            }

            $batting[] = [
                'id' => $row->player_id,
                'name' => $name,
                'photo' => $row->player?->photo_url,
                'runs' => $runs,
                'balls' => $balls,
                'fours' => (int) $row->fours,
                'sixes' => (int) $row->sixes,
                'sr' => $balls > 0 ? number_format($runs * 100 / $balls, 2) : '0.00',
                'dismissal' => $this->formatDismissal($dismissal, $row, $playerNames),
            ];
        }

        $battedIds = array_map('intval', array_filter(array_column($batting, 'id')));

        foreach ($squadPlayers ?? collect() as $player) {
            $id = (int) $player->id;

            if (in_array($id, $battedIds, true) || isset($didNotBat['p:' . $id])) {
                continue;
            }

            $didNotBat['p:' . $id] = [
                'id' => $player->id,
                'name' => $player->name,
            ];
        }

        $bowling = $bowlRows->map(function ($row) {
            $oversFloat = $this->parseOversText($row->overs);

            return [
                'id' => $row->player_id,
                'name' => $row->player?->name ?: $row->name,
                'overs' => $row->overs,
                'maidens' => (int) $row->maidens,
                'runs' => (int) $row->runs,
                'wickets' => (int) $row->wickets,
                'wides' => (int) $row->wides,
                'noballs' => (int) $row->noballs,
                'econ' => $oversFloat > 0 ? number_format($row->runs / $oversFloat, 2) : '0.00',
            ];
        })->values()->all();

        $extras = [
            'byes' => (int) ($extrasRow?->byes ?? 0),
            'leg_byes' => (int) ($extrasRow?->leg_byes ?? 0),
            'wides' => (int) ($extrasRow?->wides ?? 0),
            'no_balls' => (int) ($extrasRow?->no_balls ?? 0),
            'total' => 0,
        ];

        $extras['total'] = (int) ($extrasRow?->total ?? 0) > 0
            ? (int) $extrasRow->total
            : $extras['byes'] + $extras['leg_byes'] + $extras['wides'] + $extras['no_balls'];

        if ($extras['total'] <= 0) {
            $extras['total'] = (int) ($extrasColumn ?? 0);
        }

        $fow = $fowRows->map(function ($f) {
            $name = $f->player?->name ?: (string) $f->name;
            $scoreTxt = trim(trim((string) $f->score) . '-' . trim((string) $f->wicket_no), '-');

            return [
                'id' => $f->player_id,
                'name' => $name,
                'score' => $scoreTxt !== '' ? $scoreTxt : '-',
                'over' => (string) ($f->over ?? ''),
            ];
        })->values()->all();

        return [
            'batting' => $batting,
            'did_not_bat' => array_values($didNotBat),
            'bowling' => $bowling,
            'fow' => $fow,
            'extras' => $extras['total'],
            'extras_breakdown' => $extras,
            'total' => $teamRuns,
            'wickets' => $teamWickets,
            'overs' => $overs,
        ];
    }

    private function formatDismissal(string $dismissal, $row, array $playerNames): string
    {
        $type = mb_strtolower(trim($dismissal));
        $bowler = $playerNames[$row->bowler_id] ?? null;
        $fielder = $playerNames[$row->fielder_id] ?? null;

        switch ($type) {
            case 'caught':
                if ($fielder && $bowler && (int) $row->fielder_id === (int) $row->bowler_id) {
                    return "c & b {$bowler}";
                }

                if ($fielder && $bowler) {
                    return "c {$fielder} b {$bowler}";
                }

                return $fielder ? "c {$fielder}" : ($bowler ? "c b {$bowler}" : 'caught');
            case 'bowled':
                return $bowler ? "b {$bowler}" : 'bowled';
            case 'lbw':
                return $bowler ? "lbw b {$bowler}" : 'lbw';
            case 'stumped':
                if ($fielder && $bowler) {
                    return "st {$fielder} b {$bowler}";
                }

                return $fielder ? "st {$fielder}" : 'stumped';
            case 'run out':
                return $fielder ? "run out ({$fielder})" : 'run out';
            case 'not out':
            case '':
                return 'not out';
            default:
                return ucfirst($type);
        }
    }

    private function parseOversText(?string $overs): float
    {
        if (!$overs || $overs === '-') {
            return 0.0;
        }

        $parts = explode('.', $overs, 2);

        return (float) $parts[0] + ((int) ($parts[1] ?? 0)) / 6;
    }

    private function buildSquad($players): array
    {
        $ids = $players->pluck('id')->filter()->map(fn ($id) => (int) $id)->values()->all();

        $batAgg = collect();
        $bowlAgg = collect();

        if ($ids) {
            $batAgg = MatchPlayerStat::query()
                ->whereIn('player_id', $ids)
                ->where('stat_type', 'batting')
                ->whereRaw("LOWER(TRIM(COALESCE(dismissal, ''))) <> 'did not bat'")
                ->selectRaw('player_id, COUNT(*) AS innings_count, COALESCE(SUM(runs), 0) AS runs_total, COALESCE(SUM(balls), 0) AS balls_total, COALESCE(MAX(runs), 0) AS highest, SUM(CASE WHEN runs >= 100 THEN 1 ELSE 0 END) AS hundreds, SUM(CASE WHEN runs >= 50 AND runs < 100 THEN 1 ELSE 0 END) AS fifties')
                ->groupBy('player_id')
                ->get()
                ->keyBy('player_id');

            $bowlAgg = MatchPlayerStat::query()
                ->whereIn('player_id', $ids)
                ->where('stat_type', 'bowling')
                ->selectRaw("player_id, COALESCE(SUM(runs), 0) AS runs_conceded, COALESCE(SUM(CASE WHEN overs IS NULL OR overs = '' THEN 0 ELSE FLOOR(CAST(overs AS DECIMAL(6,2))) * 6 + ROUND((CAST(overs AS DECIMAL(6,2)) - FLOOR(CAST(overs AS DECIMAL(6,2)))) * 10) END), 0) AS balls_bowled")
                ->groupBy('player_id')
                ->get()
                ->keyBy('player_id');
        }

        return $players->map(function ($p) use ($batAgg, $bowlAgg) {
            $bat = $batAgg->get($p->id);
            $bowl = $bowlAgg->get($p->id);

            $balls = (int) ($bat->balls_total ?? 0);
            $batRuns = (int) ($bat->runs_total ?? 0);
            $ballsBowled = (int) ($bowl->balls_bowled ?? 0);
            $runsConceded = (int) ($bowl->runs_conceded ?? 0);

            return [
                'id' => $p->id,
                'name' => $p->display_name,
                'photo' => $p->photo_url,
                'matches' => (int) $p->matches_played,
                'innings' => (int) ($bat->innings_count ?? 0),
                'runs' => (int) $p->runs,
                'avg' => $p->matches_played > 0 ? round($p->runs / $p->matches_played, 2) : '-',
                'hs' => $bat ? (int) $bat->highest : '-',
                'bat_sr' => $balls > 0 ? number_format($batRuns * 100 / $balls, 2) : '-',
                'fifties' => $bat ? (int) $bat->fifties : '-',
                'hundreds' => $bat ? (int) $bat->hundreds : '-',
                'wickets' => (int) $p->wickets,
                'economy' => $ballsBowled > 0 ? number_format($runsConceded / ($ballsBowled / 6), 2) : '-',
            ];
        })->all();
    }
}
