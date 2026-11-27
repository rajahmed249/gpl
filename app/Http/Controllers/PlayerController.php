<?php

namespace App\Http\Controllers;

use App\Models\CricketMatch;
use App\Models\MatchPlayerStat;
use App\Models\Player;
use Illuminate\Http\Request;

class PlayerController extends Controller
{
    public function index(Request $request)
    {
        $role = $request->query('role');
        $teamSlug = $request->query('team');
        $category = $request->query('category');
        $origin = $request->query('origin');
        $categories = Player::CATEGORIES;
        $origins = Player::ORIGINS;

        if ($category && ! in_array($category, $categories, true)) {
            $category = null;
        }

        if ($origin && ! in_array($origin, $origins, true)) {
            $origin = null;
        }

        $teams = \App\Models\Team::query()
            ->whereIn('id', Player::query()
                ->where('frontend_show', 1)
                ->whereNotNull('team_id')
                ->select('team_id'))
            ->orderBy('name')
            ->get();

        $query = Player::query()
            ->with('team')
            ->leftJoin('teams', 'teams.id', '=', 'players.team_id')
            ->select('players.*')
            ->where('players.frontend_show', 1)
            ->orderByRaw('teams.name IS NULL')
            ->orderBy('teams.name')
            ->orderByDesc('players.is_captain')
            ->orderByDesc('players.is_vice_captain')
            ->orderBy('players.id');

        if ($teamSlug && ! $teams->contains('slug', $teamSlug)) {
            $teamSlug = null;
        }

        if ($teamSlug) {
            $query->where('teams.slug', $teamSlug);
        }

        if ($role) {
            $query->where('players.role', $role);
        }

        if ($category) {
            $query->where('players.player_category', $category);
        }

        if ($origin) {
            $query->where('players.origin', $origin);
        }

        return view('frontend.players.index', [
            'role' => $role,
            'teamSlug' => $teamSlug,
            'category' => $category,
            'origin' => $origin,
            'categories' => $categories,
            'origins' => $origins,
            'teams' => $teams,
            'players' => $query->paginate(12)->withQueryString(),
        ]);
    }

    public function profile(Request $request, Player $player)
    {
        if ((string) $request->route()->originalParameter('player') !== $player->slug) {
            return redirect()->route('players.profile', $player);
        }

        return view('frontend.players.profile', [
            'player' => $player,
            'stats' => $this->buildStatistics($player),
        ]);
    }

    private function buildStatistics(Player $player): array
    {
        $matches = CricketMatch::query()
            ->where('status', 'completed')
            ->where(function ($query) use ($player) {
                $query->whereHas('squad', fn ($squad) => $squad->where('players.id', $player->id))
                    ->orWhereHas('stats', fn ($stats) => $stats->where('player_id', $player->id));
            })
            ->with('tournament')
            ->orderBy('match_date')
            ->orderBy('id')
            ->get();

        if ($matches->isEmpty()) {
            return ['batting' => [], 'bowling' => [], 'fielding' => []];
        }

        $groupByMatch = [];
        $groups = [];

        foreach ($matches as $match) {
            $key = $match->tournament_id
                ? 't:' . $match->tournament_id
                : 'y:' . ($match->match_date?->year ?? 'unknown');

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'label' => $match->tournament?->display_name
                        ?: ($match->match_date?->format('Y') ?: $match->match_name ?: 'N/A'),
                    'matches' => 0,
                    'batting' => [
                        'innings' => 0, 'not_outs' => 0, 'runs' => 0, 'balls' => 0,
                        'fours' => 0, 'sixes' => 0, 'fifties' => 0, 'hundreds' => 0, 'ducks' => 0, 'hs' => 0,
                    ],
                    'bowling' => [
                        'innings' => 0, 'balls' => 0, 'maidens' => 0, 'runs' => 0,
                        'wickets' => 0, 'threes' => 0, 'fives' => 0,
                        'best_wickets' => -1, 'best_runs' => 0,
                    ],
                    'fielding' => ['catches' => 0, 'stumps' => 0, 'run_outs' => 0],
                ];
            }

            $groups[$key]['matches']++;
            $groupByMatch[$match->id] = $key;
        }

        $rows = MatchPlayerStat::query()
            ->whereIn('match_id', $matches->pluck('id'))
            ->where(function ($query) use ($player) {
                $query->where('player_id', $player->id)
                    ->orWhere('fielder_id', $player->id)
                    ->orWhere('bowler_id', $player->id);
            })
            ->get();

        foreach ($rows as $row) {
            $key = $groupByMatch[$row->match_id] ?? null;

            if (! $key) {
                continue;
            }

            $dismissal = mb_strtolower(trim((string) $row->dismissal));

            if ($row->stat_type === 'batting'
                && (int) $row->player_id === (int) $player->id
                && $dismissal !== 'did not bat') {
                $runs = (int) $row->runs;
                $balls = (int) $row->balls;

                if ($dismissal !== '' || $runs > 0 || $balls > 0) {
                    $bat = &$groups[$key]['batting'];

                    $bat['innings']++;
                    $bat['not_outs'] += $dismissal === 'not out' ? 1 : 0;
                    $bat['runs'] += $runs;
                    $bat['balls'] += $balls;
                    $bat['fours'] += (int) $row->fours;
                    $bat['sixes'] += (int) $row->sixes;
                    $bat['fifties'] += $runs >= 50 && $runs < 100 ? 1 : 0;
                    $bat['hundreds'] += $runs >= 100 ? 1 : 0;
                    $isOut = $dismissal !== '' && $dismissal !== 'not out' && ! str_contains($dismissal, 'retired');
                    $bat['ducks'] += $runs === 0 && $isOut ? 1 : 0;
                    $bat['hs'] = max($bat['hs'], $runs);

                    unset($bat);
                }
            }

            if ($row->stat_type === 'bowling' && (int) $row->player_id === (int) $player->id) {
                $balls = (int) $row->balls ?: $this->oversToBalls($row->overs);
                $wickets = (int) $row->wickets;
                $runs = (int) $row->runs;

                if ($balls > 0 || $runs > 0 || $wickets > 0 || (int) $row->maidens > 0) {
                    $bowl = &$groups[$key]['bowling'];

                    $bowl['innings']++;
                    $bowl['balls'] += $balls;
                    $bowl['maidens'] += (int) $row->maidens;
                    $bowl['runs'] += $runs;
                    $bowl['wickets'] += $wickets;
                    $bowl['threes'] += $wickets >= 3 && $wickets < 5 ? 1 : 0;
                    $bowl['fives'] += $wickets >= 5 ? 1 : 0;

                    if ($wickets > $bowl['best_wickets']
                        || ($wickets === $bowl['best_wickets'] && $runs < $bowl['best_runs'])) {
                        $bowl['best_wickets'] = $wickets;
                        $bowl['best_runs'] = $runs;
                    }

                    unset($bowl);
                }
            }

            // Fielding figures are derived from dismissals recorded against the batting side.
            if ($row->stat_type === 'batting') {
                $fielderId = (int) $row->fielder_id;
                $bowlerId = (int) $row->bowler_id;
                $caughtAndBowled = $dismissal === 'c&b'
                    || str_starts_with($dismissal, 'c & b')
                    || ($dismissal === 'caught' && $fielderId > 0 && $fielderId === $bowlerId);

                if ($caughtAndBowled && $bowlerId === (int) $player->id) {
                    $groups[$key]['fielding']['catches']++;
                } elseif (! $caughtAndBowled && $fielderId > 0 && $fielderId === (int) $player->id) {
                    if ($dismissal === 'caught' || str_starts_with($dismissal, 'c ')) {
                        $groups[$key]['fielding']['catches']++;
                    } elseif ($dismissal === 'stumped' || str_starts_with($dismissal, 'st ')) {
                        $groups[$key]['fielding']['stumps']++;
                    } elseif ($dismissal === 'run out' || str_starts_with($dismissal, 'run out')) {
                        $groups[$key]['fielding']['run_outs']++;
                    }
                }
            }
        }

        $batting = [];
        $bowling = [];
        $fielding = [];

        foreach ($groups as $group) {
            $bat = $group['batting'];

            $batting[] = [
                'tournament_name' => $group['label'],
                'matches' => $group['matches'],
                'innings' => $bat['innings'],
                'not_outs' => $bat['not_outs'],
                'runs' => $bat['runs'],
                'balls' => $bat['balls'],
                'avg' => $bat['innings'] > 0 ? round($bat['runs'] / $bat['innings'], 2) : 0,
                'hs' => $bat['hs'],
                'sr' => $bat['balls'] > 0 ? round(($bat['runs'] * 100) / $bat['balls'], 2) : 0,
                'fifties' => $bat['fifties'],
                'hundreds' => $bat['hundreds'],
                'ducks' => $bat['ducks'],
                'fours' => $bat['fours'],
                'sixes' => $bat['sixes'],
            ];

            $bowl = $group['bowling'];
            $overs = $bowl['balls'] / 6;

            $bowling[] = [
                'tournament_name' => $group['label'],
                'matches' => $group['matches'],
                'innings' => $bowl['innings'],
                'overs' => round($overs, 2),
                'balls' => $bowl['balls'],
                'maidens' => $bowl['maidens'],
                'runs' => $bowl['runs'],
                'wickets' => $bowl['wickets'],
                'bbi' => $bowl['best_wickets'] >= 0
                    ? $bowl['best_wickets'] . '-' . $bowl['best_runs']
                    : '0',
                'average' => $bowl['wickets'] > 0 ? round($bowl['runs'] / $bowl['wickets'], 2) : 0,
                'economy' => $overs > 0 ? round($bowl['runs'] / $overs, 2) : 0,
                'threes' => $bowl['threes'],
                'fives' => $bowl['fives'],
            ];

            $field = $group['fielding'];

            $fielding[] = [
                'tournament_name' => $group['label'],
                'matches' => $group['matches'],
                'catches' => $field['catches'],
                'stumps' => $field['stumps'],
                'run_outs' => $field['run_outs'],
            ];
        }

        return compact('batting', 'bowling', 'fielding');
    }

    private function oversToBalls(?string $overs): int
    {
        if (! $overs) {
            return 0;
        }

        [$whole, $part] = array_pad(explode('.', $overs, 2), 2, '0');

        return (int) $whole * 6 + (int) $part;
    }
}
