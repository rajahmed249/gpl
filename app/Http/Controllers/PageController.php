<?php

namespace App\Http\Controllers;

use App\Models\CricketMatch;
use App\Models\GalleryPhoto;
use App\Models\MatchPlayerStat;
use App\Models\Player;
use App\Models\SiteSetting;
use App\Models\Team;
use Illuminate\Support\Str;

class PageController extends Controller
{
    public function about()
    {
        $completed = CricketMatch::completed()->get();
        $bn = app()->getLocale() === 'bn';

        return view('frontend.pages.about', [
            'matchesPlayed' => $completed->count(),
            'wins' => $completed->where('won', true)->count(),
            'playerCount' => Player::count(),
            'whoHtml' => $this->sanitizeRichText(SiteSetting::get($bn ? 'about_who_text_bn' : 'about_who_text', __('site.about.who_text'))),
            'believeText' => SiteSetting::get($bn ? 'about_believe_text_bn' : 'about_believe_text', __('site.about.believe_text')),
            'missionText' => SiteSetting::get($bn ? 'about_mission_text_bn' : 'about_mission_text', __('site.about.mission_text')),
            'visionText' => SiteSetting::get($bn ? 'about_vision_text_bn' : 'about_vision_text', __('site.about.vision_text')),
            'homeText' => SiteSetting::get($bn ? 'about_home_text_bn' : 'about_home_text', __('site.about.home_text')),
            'since' => SiteSetting::get('about_since', '2024'),
        ]);
    }

    public function gallery()
    {
        $photos = GalleryPhoto::photos()
            ->orderByDesc('date')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(12);

        return view('frontend.pages.gallery', ['photos' => $photos]);
    }

    public function galleryVideos()
    {
        $videos = GalleryPhoto::videos()
            ->orderByDesc('date')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(9);

        return view('frontend.pages.gallery-videos', ['videos' => $videos]);
    }

    public function teams()
    {
        return view('frontend.pages.teams', [
            'teams' => $this->buildTeams(),
        ]);
    }

    public function teamProfile(string $team)
    {
        $teams = $this->buildTeams();
        $slug = $team;

        if (is_numeric($team)) {
            foreach ($teams as $teamSlug => $teamData) {
                if (isset($teamData['id']) && (string) $teamData['id'] === (string) $team) {
                    $slug = $teamSlug;
                    break;
                }
            }
        }

        if (! isset($teams[$slug])) {
            abort(404);
        }

        if ((string) $team !== $slug) {
            return redirect()->route('teams.profile', $slug);
        }

        $teamData = $teams[$slug];
        $dbTeam = Team::where('slug', $slug)->first();

        $players = collect();

        if ($dbTeam) {
            $players = Player::where('team_id', $dbTeam->id)
                ->where('frontend_show', 1)
                ->orderByDesc('is_captain')
                ->orderByDesc('is_vice_captain')
                ->orderBy('id')
                ->get();
        } elseif ($teamData['is_rcb']) {
            $players = Player::where('frontend_show', 1)
                ->orderByDesc('is_captain')
                ->orderByDesc('is_vice_captain')
                ->orderBy('id')
                ->get();
        }

        $teamMatches = CricketMatch::query()
            ->when(isset($teamData['id']),
                fn ($q) => $q->where(function ($sub) use ($teamData) {
                    $sub->where('home_team_id', $teamData['id'])
                        ->orWhere('opponent_team_id', $teamData['id']);
                }))
            ->when(! isset($teamData['id']),
                fn ($q) => $q->where('opponent_name', $teamData['name']))
            ->orderByDesc('match_number')
            ->orderByDesc('match_date')
            ->get();

        return view('frontend.teams.profile', [
            'team' => $teamData,
            'players' => $players,
            'leaders' => $this->teamLeaders($players),
            'teamMatches' => $teamMatches,
        ]);
    }

    private function teamLeaders($players): array
    {
        $keys = [
            'runs', 'highest', 'batting_average', 'strike_rate', 'hundreds', 'fifties',
            'fours', 'sixes', 'nineties', 'ducks',
            'wickets', 'best_bowling', 'bowling_average', 'economy', 'bowling_strike_rate',
            'five_wickets', 'wides', 'noballs', 'catches', 'run_outs',
        ];

        $empty = array_fill_keys($keys, collect());

        $ids = $players->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            return $empty;
        }

        $matchIds = CricketMatch::query()
            ->where('status', 'completed')
            ->where(function ($query) use ($ids) {
                $query->whereHas('squad', fn ($squad) => $squad->whereIn('players.id', $ids))
                    ->orWhereHas('stats', fn ($stats) => $stats->whereIn('player_id', $ids));
            })
            ->pluck('id');

        if ($matchIds->isEmpty()) {
            return $empty;
        }

        $rows = MatchPlayerStat::query()
            ->whereIn('match_id', $matchIds)
            ->where(function ($query) use ($ids) {
                $query->whereIn('player_id', $ids)
                    ->orWhereIn('fielder_id', $ids)
                    ->orWhereIn('bowler_id', $ids);
            })
            ->get();

        $batting = [];
        $bowling = [];
        $catches = [];
        $runOuts = [];

        foreach ($rows as $row) {
            $playerId = (int) $row->player_id;
            $isTeammate = in_array($playerId, $ids, true);
            $dismissal = mb_strtolower(trim((string) $row->dismissal));

            if ($row->stat_type === 'batting' && $isTeammate && $dismissal !== 'did not bat') {
                $runs = (int) $row->runs;
                $notOut = $dismissal === 'not out' || $dismissal === 'retired hurt';

                $batting[$playerId] ??= [
                    'runs' => 0, 'innings' => 0, 'not_outs' => 0, 'balls' => 0,
                    'fours' => 0, 'sixes' => 0, 'hundreds' => 0, 'fifties' => 0,
                    'nineties' => 0, 'ducks' => 0, 'hs' => 0, 'hs_star' => false,
                ];

                $bat = &$batting[$playerId];
                $bat['innings']++;
                $bat['not_outs'] += $notOut ? 1 : 0;
                $bat['runs'] += $runs;
                $bat['balls'] += (int) $row->balls;
                $bat['fours'] += (int) $row->fours;
                $bat['sixes'] += (int) $row->sixes;
                $bat['hundreds'] += $runs >= 100 ? 1 : 0;
                $bat['fifties'] += $runs >= 50 && $runs < 100 ? 1 : 0;
                $bat['nineties'] += $runs >= 90 && $runs < 100 ? 1 : 0;
                $bat['ducks'] += $runs === 0 && ! $notOut ? 1 : 0;

                if ($runs > $bat['hs'] || ($runs === $bat['hs'] && $notOut)) {
                    $bat['hs'] = $runs;
                    $bat['hs_star'] = $notOut;
                }

                unset($bat);
            }

            if ($row->stat_type === 'bowling' && $isTeammate) {
                $balls = (int) $row->balls ?: $this->oversToBalls($row->overs);
                $wickets = (int) $row->wickets;
                $runs = (int) $row->runs;

                if ($balls > 0 || $runs > 0 || $wickets > 0 || (int) $row->maidens > 0) {
                    $bowling[$playerId] ??= [
                        'balls' => 0, 'runs' => 0, 'wickets' => 0, 'fives' => 0,
                        'best_wickets' => -1, 'best_runs' => 0, 'wides' => 0, 'noballs' => 0,
                    ];

                    $bowl = &$bowling[$playerId];
                    $bowl['balls'] += $balls;
                    $bowl['runs'] += $runs;
                    $bowl['wickets'] += $wickets;
                    $bowl['fives'] += $wickets >= 5 ? 1 : 0;
                    $bowl['wides'] += (int) $row->wides;
                    $bowl['noballs'] += (int) $row->noballs;

                    if ($wickets > $bowl['best_wickets']
                        || ($wickets === $bowl['best_wickets'] && $runs < $bowl['best_runs'])) {
                        $bowl['best_wickets'] = $wickets;
                        $bowl['best_runs'] = $runs;
                    }

                    unset($bowl);
                }
            }

            if ($row->stat_type !== 'batting') {
                continue;
            }

            $fielderId = (int) $row->fielder_id;
            $bowlerId = (int) $row->bowler_id;

            $caughtAndBowled = $dismissal === 'c&b'
                || str_starts_with($dismissal, 'c & b')
                || ($dismissal === 'caught' && $fielderId > 0 && $fielderId === $bowlerId);

            if ($caughtAndBowled) {
                if (in_array($bowlerId, $ids, true)) {
                    $catches[$bowlerId] = ($catches[$bowlerId] ?? 0) + 1;
                }
            } elseif ($dismissal === 'caught' || str_starts_with($dismissal, 'c ')) {
                if ($fielderId > 0 && in_array($fielderId, $ids, true)) {
                    $catches[$fielderId] = ($catches[$fielderId] ?? 0) + 1;
                }
            } elseif ($dismissal === 'run out' || str_starts_with($dismissal, 'run out')) {
                if ($fielderId > 0 && in_array($fielderId, $ids, true)) {
                    $runOuts[$fielderId] = ($runOuts[$fielderId] ?? 0) + 1;
                }
            }
        }

        $playersById = $players->keyBy('id');
        $format = fn ($number) => rtrim(rtrim(number_format((float) $number, 2, '.', ''), '0'), '.');
        $maps = array_fill_keys($keys, []);

        foreach ($batting as $id => $bat) {
            $dismissals = $bat['innings'] - $bat['not_outs'];

            if ($bat['runs'] > 0) {
                $maps['runs'][$id] = ['sort' => $bat['runs'], 'value' => (string) $bat['runs']];
            }

            if ($bat['hs'] > 0) {
                $maps['highest'][$id] = ['sort' => $bat['hs'], 'value' => $bat['hs'] . ($bat['hs_star'] ? '*' : '')];
            }

            if ($dismissals >= 3) {
                $average = $bat['runs'] / $dismissals;
                $maps['batting_average'][$id] = ['sort' => $average, 'value' => $format($average)];
            }

            if ($bat['balls'] >= 30) {
                $rate = $bat['runs'] * 100 / $bat['balls'];
                $maps['strike_rate'][$id] = ['sort' => $rate, 'value' => $format($rate)];
            }

            foreach (['hundreds', 'fifties', 'fours', 'sixes', 'nineties', 'ducks'] as $stat) {
                if ($bat[$stat] > 0) {
                    $maps[$stat][$id] = ['sort' => $bat[$stat], 'value' => (string) $bat[$stat]];
                }
            }
        }

        foreach ($bowling as $id => $bowl) {
            $overs = $bowl['balls'] / 6;

            if ($bowl['wickets'] > 0) {
                $maps['wickets'][$id] = ['sort' => $bowl['wickets'], 'value' => (string) $bowl['wickets']];
            }

            if ($bowl['best_wickets'] > 0) {
                $maps['best_bowling'][$id] = [
                    'sort' => $bowl['best_wickets'] * 10000 - $bowl['best_runs'],
                    'value' => $bowl['best_wickets'] . '-' . $bowl['best_runs'],
                ];
            }

            if ($bowl['wickets'] >= 3) {
                $average = $bowl['runs'] / $bowl['wickets'];
                $strikeRate = $bowl['balls'] / $bowl['wickets'];
                $maps['bowling_average'][$id] = ['sort' => $average, 'value' => $format($average)];
                $maps['bowling_strike_rate'][$id] = ['sort' => $strikeRate, 'value' => $format($strikeRate)];
            }

            if ($overs >= 5) {
                $economy = $bowl['runs'] / $overs;
                $maps['economy'][$id] = ['sort' => $economy, 'value' => $format($economy)];
            }

            if ($bowl['fives'] > 0) {
                $maps['five_wickets'][$id] = ['sort' => $bowl['fives'], 'value' => (string) $bowl['fives']];
            }

            if ($bowl['wides'] > 0) {
                $maps['wides'][$id] = ['sort' => $bowl['wides'], 'value' => (string) $bowl['wides']];
            }

            if ($bowl['noballs'] > 0) {
                $maps['noballs'][$id] = ['sort' => $bowl['noballs'], 'value' => (string) $bowl['noballs']];
            }
        }

        foreach (['catches' => $catches, 'run_outs' => $runOuts] as $key => $values) {
            foreach ($values as $id => $count) {
                if ($count > 0) {
                    $maps[$key][$id] = ['sort' => $count, 'value' => (string) $count];
                }
            }
        }

        $ascending = ['bowling_average', 'economy', 'bowling_strike_rate'];

        $leaders = [];

        foreach ($keys as $key) {
            $entries = collect(array_filter(
                $maps[$key],
                fn ($entry, $id) => $playersById->has($id),
                ARRAY_FILTER_USE_BOTH
            ));

            $entries = in_array($key, $ascending, true)
                ? $entries->sortBy('sort')
                : $entries->sortByDesc('sort');

            $leaders[$key] = $entries->take(5)
                ->map(fn ($entry, $id) => ['player' => $playersById->get($id), 'value' => $entry['value']])
                ->values();
        }

        return $leaders;
    }

    private function oversToBalls(?string $overs): int
    {
        if (! $overs) {
            return 0;
        }

        [$whole, $part] = array_pad(explode('.', $overs, 2), 2, '0');

        return (int) $whole * 6 + (int) $part;
    }

    public function records()
    {
        $rcbTeam = Team::where('is_rcb', true)->first();
        $rcbId = $rcbTeam?->id ?? 1;

        $matches = CricketMatch::completed()->get();

        $opponentIds = $matches->pluck('opponent_team_id')->filter()->unique();
        $teams = Team::whereIn('id', $opponentIds)->get()->keyBy('id');

        $opponents = [];

        foreach ($opponentIds as $oppId) {
            $team = $teams->get($oppId);
            $oppMatches = $matches->where('opponent_team_id', $oppId);

            $played = $oppMatches->count();
            $won = $oppMatches->where('won', true)->count();
            $lost = $oppMatches->where('won', false)->whereNotNull('won')->count();
            $draw = $played - $won - $lost;

            $opponents[] = [
                'id' => $oppId,
                'name' => $team?->display_name ?? $oppMatches->first()->display_opponent_name,
                'logo' => $team?->logo ?? $oppMatches->first()->opponent_logo,
                'slug' => $team?->slug,
                'played' => $played,
                'won' => $won,
                'lost' => $lost,
                'draw' => $draw,
                'w_l' => $lost > 0 ? round($won / $lost, 2) : ($won > 0 ? $won : 0),
                'w_percent' => $played > 0 ? round(($won / $played) * 100, 1) : 0,
                'l_percent' => $played > 0 ? round(($lost / $played) * 100, 1) : 0,
                'd_percent' => $played > 0 ? round(($draw / $played) * 100, 1) : 0,
                'matches' => $oppMatches->take(5)->values(),
            ];
        }

        usort($opponents, fn ($a, $b) => $b['played'] <=> $a['played']);

        $totalMatches = collect($opponents)->sum('played');
        $totalWins = collect($opponents)->sum('won');
        $totalLosses = collect($opponents)->sum('lost');
        $totalDraws = collect($opponents)->sum('draw');
        $winPercentage = $totalMatches > 0 ? round(($totalWins / $totalMatches) * 100, 1) : 0;

        $page = max(1, (int) request()->get('page', 1));
        $perPage = 10;
        $paged = array_slice($opponents, ($page - 1) * $perPage, $perPage);

        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
            $paged,
            count($opponents),
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );

        return view('frontend.pages.records', [
            'opponents' => $paginator,
            'totalMatches' => $totalMatches,
            'totalWins' => $totalWins,
            'totalLosses' => $totalLosses,
            'totalDraws' => $totalDraws,
            'winPercentage' => $winPercentage,
            'rcbId' => $rcbId,
        ]);
    }

    public function pointsTable()
    {
        $rows = array_values($this->buildTeams());

        foreach ($rows as &$row) {
            $row['points'] = ($row['won'] ?? 0) * 2;
        }
        unset($row);

        usort($rows, function ($a, $b) {
            return ($b['points'] <=> $a['points'])
                ?: ($b['won'] <=> $a['won'])
                ?: ($a['played'] <=> $b['played'])
                ?: strcmp($a['display_name'], $b['display_name']);
        });

        $page = max(1, (int) request()->get('page', 1));
        $perPage = 10;
        $paged = array_slice($rows, ($page - 1) * $perPage, $perPage);

        foreach ($paged as $index => &$row) {
            $row['position'] = ($page - 1) * $perPage + $index + 1;
        }
        unset($row);

        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
            $paged,
            count($rows),
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );

        return view('frontend.pages.points-table', [
            'rows' => $paginator,
            'updatedAt' => now(),
        ]);
    }

    public function contact()
    {
        $bn = app()->getLocale() === 'bn';

        return view('frontend.pages.contact', [
            'location' => SiteSetting::get($bn ? 'contact_location_bn' : 'contact_location', $bn ? 'গোয়ারডোবা, দেওয়ানগঞ্জ, জামালপুর, বাংলাদেশ' : 'Goyardoba, Dewanganj, Jamalpur, Bangladesh'),
            'phone' => SiteSetting::get('contact_phone', '+880 1775-781203'),
            'email' => SiteSetting::get('contact_email', 'info@goyardoba.com'),
            'whatsapp' => SiteSetting::get('contact_whatsapp', 'https://wa.me/8801674297522'),
        ]);
    }

    private function buildTeams(): array
    {
        return \App\Support\TeamDirectory::build();
    }

    private function sanitizeRichText(?string $html): string
    {
        $html = trim((string) $html);

        if ($html === '') {
            return '';
        }

        if (!preg_match('/<[a-z][^>]*>/i', $html)) {
            return nl2br(e($html));
        }

        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('#\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html);
        $html = preg_replace('#\s+(class|id|style|target|rel)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html);
        $html = preg_replace_callback('#<a\b([^>]*)>#i', function ($m) {
            if (!preg_match('#\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $m[1], $h)) {
                return '<a>';
            }

            $url = $h[1] !== '' ? $h[1] : ($h[2] ?? '');

            if (!preg_match('#^(https?://|mailto:|/|\#)#i', $url)) {
                return '<a>';
            }

            return '<a href="' . e($url) . '" target="_blank" rel="noopener noreferrer">';
        }, $html);

        return trim(strip_tags($html, '<p><br><strong><b><em><i><ul><ol><li><h3><h4><h5><a><hr>'));
    }
}
