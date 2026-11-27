<?php

namespace App\Support;

use App\Models\CricketMatch;
use App\Models\MatchCommentary;
use App\Models\MatchExtra;
use App\Models\MatchFallOfWicket;
use App\Models\MatchLiveBall;
use App\Models\MatchLiveState;
use App\Models\MatchPlayerStat;
use App\Models\Player;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ball-by-ball live scoring engine.
 *
 * Every delivery is stored as an event in match_live_balls. After each change the whole
 * innings is replayed and written into the existing scorecard tables (match_player_stats,
 * match_extras, match_fall_of_wickets, match_commentaries, matches.*_score), so the normal
 * scoreboard page, points logic etc. keep working. A small JSON snapshot is cached on the
 * live state row for the public live cards.
 */
class LiveScore
{
    public const WICKET_TYPES = ['bowled', 'caught', 'lbw', 'stumped', 'run out', 'hit wicket'];

    private const BOWLER_CREDIT = ['bowled', 'caught', 'lbw', 'stumped', 'hit wicket'];

    public static function maxOversFromFormat(?string $format): int
    {
        preg_match('/(\d+)/', (string) $format, $m);
        $n = (int) ($m[1] ?? 15);

        return $n > 0 && $n <= 50 ? $n : 15;
    }

    /** Creates the live-scoring tables if the migration has not been run yet. */
    public static function ensureTables(): void
    {
        static $checked = false;

        if ($checked) {
            return;
        }

        if (! Schema::hasTable('match_live_states') || ! Schema::hasTable('match_live_balls')) {
            Artisan::call('migrate', [
                '--path' => 'database/migrations/2026_11_26_000001_create_live_scoring_tables.php',
                '--force' => true,
            ]);
        }

        $checked = true;
    }

    public static function state(CricketMatch $match): MatchLiveState
    {
        return MatchLiveState::firstOrCreate(
            ['match_id' => $match->id],
            [
                'batting_side' => 'rcb',
                'first_batting_side' => 'rcb',
                'innings_no' => 1,
                'max_overs' => self::maxOversFromFormat($match->format),
            ]
        );
    }

    public static function sidePlayers(CricketMatch $match, string $side): Collection
    {
        $teamId = $side === 'opponent' ? $match->opponent_team_id : $match->home_team_id;

        if (! $teamId) {
            return collect();
        }

        $list = $match->squad()->orderBy('players.id')->get()
            ->filter(fn ($p) => (int) $p->team_id === (int) $teamId)->values();

        if ($list->isEmpty()) {
            $list = Player::where('team_id', $teamId)->orderBy('id')->get();
        }

        return $list;
    }

    public static function other(string $side): string
    {
        return $side === 'rcb' ? 'opponent' : 'rcb';
    }

    // ------------------------------------------------------------------ actions

    public static function setup(CricketMatch $match, string $battingSide, ?int $maxOvers, ?string $tossSide = null, ?string $tossElected = null): void
    {
        DB::transaction(function () use ($match, $battingSide, $maxOvers, $tossSide, $tossElected) {
            $st = MatchLiveState::where('match_id', $match->id)->lockForUpdate()->first() ?? self::state($match);

            if (MatchLiveBall::where('match_id', $match->id)->exists()) {
                return;
            }

            $st->batting_side = $battingSide;
            $st->first_batting_side = $battingSide;
            $st->innings_no = 1;
            $st->target = null;
            $st->striker_id = $st->non_striker_id = $st->bowler_id = null;
            if ($maxOvers) {
                $st->max_overs = max(1, min(50, $maxOvers));
            }
            $st->save();

            if ($match->status !== 'live') {
                $match->update(['status' => 'live']);
            }

            if (in_array($tossSide, ['rcb', 'opponent'], true) && in_array($tossElected, ['bat', 'bowl'], true)) {
                $tossTeamId = $tossSide === 'rcb' ? $match->home_team_id : $match->opponent_team_id;
                if ($tossTeamId) {
                    $match->update(['toss_winner_id' => $tossTeamId, 'toss_elected' => $tossElected]);
                }
            }

            self::touch($match, $st);
        });
    }

    public static function addBall(CricketMatch $match, array $in): array
    {
        return DB::transaction(function () use ($match, $in) {
            $st = MatchLiveState::where('match_id', $match->id)->lockForUpdate()->first() ?? self::state($match);

            $token = (string) ($in['token'] ?? '');
            if ($token !== '' && $st->last_token === $token) {
                return ['ok' => true];
            }

            if (! $st->striker_id || ! $st->non_striker_id) {
                return ['ok' => false, 'error' => 'batters'];
            }
            if (! $st->bowler_id) {
                return ['ok' => false, 'error' => 'bowler'];
            }

            $side = $st->batting_side;
            $events = MatchLiveBall::where('match_id', $match->id)->where('side', $side)->orderBy('seq')->get();
            $r = self::replay($events);

            if (self::inningsOver($st, $r)) {
                return ['ok' => false, 'error' => 'innings_over'];
            }

            $extra = in_array($in['extra'] ?? null, ['wd', 'nb', 'bye', 'lb'], true) ? $in['extra'] : null;
            $runs = max(0, min(7, (int) ($in['runs'] ?? 0)));
            $batRuns = 0;
            $extraRuns = 0;

            switch ($extra) {
                case 'wd':
                    $extraRuns = $runs;
                    break;
                case 'bye':
                case 'lb':
                    $extraRuns = max(1, $runs);
                    break;
                default:
                    $batRuns = $runs;
            }

            $isWicket = ! empty($in['wicket']);
            $type = (string) ($in['wicket_type'] ?? '');
            $outId = null;
            $fielder = (int) ($in['fielder_id'] ?? 0) ?: null;

            if ($isWicket) {
                if (! in_array($type, self::WICKET_TYPES, true)) {
                    return ['ok' => false, 'error' => 'wicket_type'];
                }
                if ($extra === 'nb' && $type !== 'run out') {
                    return ['ok' => false, 'error' => 'nb_wicket'];
                }
                if ($extra === 'wd' && ! in_array($type, ['stumped', 'run out', 'hit wicket'], true)) {
                    return ['ok' => false, 'error' => 'wd_wicket'];
                }
                $outId = ($type === 'run out' && ($in['out'] ?? '') === 'non_striker') ? $st->non_striker_id : $st->striker_id;
            }

            $seq = (int) $events->max('seq') + 1;

            MatchLiveBall::create([
                'match_id' => $match->id,
                'side' => $side,
                'seq' => $seq,
                'striker_id' => $st->striker_id,
                'non_striker_id' => $st->non_striker_id,
                'bowler_id' => $st->bowler_id,
                'runs_bat' => $batRuns,
                'extra_type' => $extra,
                'extra_runs' => $extraRuns,
                'is_wicket' => $isWicket,
                'wicket_type' => $isWicket ? $type : null,
                'out_id' => $outId,
                'fielder_id' => $isWicket ? $fielder : null,
                'comment' => mb_substr(trim((string) ($in['comment'] ?? '')), 0, 250) ?: null,
            ]);

            // crease positions after the ball
            $striker = $st->striker_id;
            $non = $st->non_striker_id;
            $ran = $extra === 'wd' || $extra === 'bye' || $extra === 'lb' ? $extraRuns : $batRuns;

            if ($ran % 2 === 1) {
                [$striker, $non] = [$non, $striker];
            }

            if ($isWicket) {
                if ($striker === $outId) {
                    $striker = null;
                } elseif ($non === $outId) {
                    $non = null;
                }
            }

            $legal = ! in_array($extra, ['wd', 'nb'], true);
            if ($legal && ($r['legal'] + 1) % 6 === 0) {
                [$striker, $non] = [$non, $striker];
                $st->bowler_id = null;
            }

            $st->striker_id = $striker;
            $st->non_striker_id = $non;
            if ($token !== '') {
                $st->last_token = $token;
            }
            $st->save();

            self::touch($match, $st);

            return ['ok' => true];
        });
    }

    public static function undo(CricketMatch $match): array
    {
        return DB::transaction(function () use ($match) {
            $st = MatchLiveState::where('match_id', $match->id)->lockForUpdate()->first() ?? self::state($match);

            $last = MatchLiveBall::where('match_id', $match->id)->where('side', $st->batting_side)->orderByDesc('seq')->first();

            if (! $last) {
                return ['ok' => false, 'error' => 'nothing'];
            }

            $st->striker_id = $last->striker_id;
            $st->non_striker_id = $last->non_striker_id;
            $st->bowler_id = $last->bowler_id;
            $st->last_token = null;
            $st->save();

            $last->delete();

            self::touch($match, $st);

            return ['ok' => true];
        });
    }

    public static function setCrease(CricketMatch $match, array $in): array
    {
        return DB::transaction(function () use ($match, $in) {
            $st = MatchLiveState::where('match_id', $match->id)->lockForUpdate()->first() ?? self::state($match);
            $events = MatchLiveBall::where('match_id', $match->id)->where('side', $st->batting_side)->orderBy('seq')->get();
            $r = self::replay($events);

            $striker = array_key_exists('striker_id', $in) ? ((int) $in['striker_id'] ?: null) : $st->striker_id;
            $non = array_key_exists('non_striker_id', $in) ? ((int) $in['non_striker_id'] ?: null) : $st->non_striker_id;
            $bowler = array_key_exists('bowler_id', $in) ? ((int) $in['bowler_id'] ?: null) : $st->bowler_id;

            if ($striker && $striker === $non) {
                return ['ok' => false, 'error' => 'same_batter'];
            }

            foreach ([$striker, $non] as $id) {
                if ($id && ! empty($r['batters'][$id]['out'])) {
                    return ['ok' => false, 'error' => 'batter_out'];
                }
            }

            if ($bowler && $bowler === ($r['blocked_bowler'] ?? null) && $bowler !== $st->bowler_id) {
                return ['ok' => false, 'error' => 'bowler_blocked'];
            }

            $st->striker_id = $striker;
            $st->non_striker_id = $non;
            $st->bowler_id = $bowler;
            $st->save();

            self::touch($match, $st);

            return ['ok' => true];
        });
    }

    public static function swapStrike(CricketMatch $match): void
    {
        DB::transaction(function () use ($match) {
            $st = MatchLiveState::where('match_id', $match->id)->lockForUpdate()->first() ?? self::state($match);
            [$st->striker_id, $st->non_striker_id] = [$st->non_striker_id, $st->striker_id];
            $st->save();
            self::touch($match, $st);
        });
    }

    public static function setToss(CricketMatch $match, ?string $side, ?string $elected): void
    {
        if (in_array($side, ['rcb', 'opponent'], true) && in_array($elected, ['bat', 'bowl'], true)) {
            $teamId = $side === 'rcb' ? $match->home_team_id : $match->opponent_team_id;
            $match->update(['toss_winner_id' => $teamId ?: null, 'toss_elected' => $teamId ? $elected : null]);
        } else {
            $match->update(['toss_winner_id' => null, 'toss_elected' => null]);
        }

        // bump the live version so every open page refreshes the toss line immediately
        $st = self::state($match);
        self::touch($match->fresh(), $st);
    }

    public static function setNote(CricketMatch $match, ?string $note): void
    {
        $st = self::state($match);
        $st->note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 200) : null;
        $st->save();
        self::touch($match, $st);
    }

    public static function startSecondInnings(CricketMatch $match): array
    {
        return DB::transaction(function () use ($match) {
            $st = MatchLiveState::where('match_id', $match->id)->lockForUpdate()->first() ?? self::state($match);

            if ((int) $st->innings_no !== 1) {
                return ['ok' => false, 'error' => 'already_second'];
            }

            $first = $st->batting_side;
            $events = MatchLiveBall::where('match_id', $match->id)->where('side', $first)->orderBy('seq')->get();
            $r = self::replay($events);

            $st->innings_no = 2;
            $st->target = $r['runs'] + 1;
            $st->batting_side = self::other($first);
            $st->striker_id = $st->non_striker_id = $st->bowler_id = null;
            $st->last_token = null;
            $st->save();

            self::touch($match, $st);

            return ['ok' => true];
        });
    }

    public static function finish(CricketMatch $match, ?string $resultText, ?int $winnerTeamId, ?int $pomId): void
    {
        $rcbTeam = $match->homeTeam;

        $match->update([
            'status' => 'completed',
            'result_text' => $resultText ?: null,
            'winner_team_id' => $winnerTeamId,
            'player_of_match_id' => $pomId,
            'won' => ($rcbTeam && $winnerTeamId) ? ((int) $winnerTeamId === (int) $rcbTeam->id) : null,
        ]);

        $st = self::state($match);
        $st->save();
        self::touch($match->fresh(), $st);
    }

    /** Suggested result text + winner id for the finish panel. */
    public static function suggestResult(CricketMatch $match): array
    {
        $st = self::state($match);
        $first = $st->first_batting_side ?: 'rcb';
        $second = self::other($first);

        $r1 = self::replay(MatchLiveBall::where('match_id', $match->id)->where('side', $first)->orderBy('seq')->get());
        $r2 = self::replay(MatchLiveBall::where('match_id', $match->id)->where('side', $second)->orderBy('seq')->get());

        $name = fn ($side) => $side === 'rcb' ? $match->home_name : $match->opponent_name;
        $tid = fn ($side) => $side === 'rcb' ? $match->home_team_id : $match->opponent_team_id;

        if ($r2['legal'] === 0 && $r2['runs'] === 0) {
            return ['text' => '', 'winner' => null];
        }

        if ($r2['runs'] > $r1['runs']) {
            $w = max(0, 10 - $r2['wkts']);

            return ['text' => $name($second) . ' won by ' . $w . ' wicket' . ($w === 1 ? '' : 's') . '.', 'winner' => $tid($second)];
        }

        if ($r2['runs'] === $r1['runs']) {
            return ['text' => 'Match tied.', 'winner' => null];
        }

        $d = $r1['runs'] - $r2['runs'];

        return ['text' => $name($first) . ' won by ' . $d . ' run' . ($d === 1 ? '' : 's') . '.', 'winner' => $tid($first)];
    }

    // ------------------------------------------------------------------ engine

    public static function inningsOver(MatchLiveState $st, array $r): bool
    {
        if ($r['legal'] >= $st->max_overs * 6 || $r['wkts'] >= 10) {
            return true;
        }

        return (int) $st->innings_no === 2 && $st->target && $r['runs'] >= $st->target;
    }

    private static function oversText(int $legal): string
    {
        return intdiv($legal, 6) . '.' . ($legal % 6);
    }

    /**
     * Replay events of ONE innings.
     */
    public static function replay(Collection $events): array
    {
        $batters = [];
        $bowlers = [];
        $extras = ['byes' => 0, 'leg_byes' => 0, 'wides' => 0, 'no_balls' => 0];
        $fow = [];
        $overs = []; // over index => ['tokens'=>[], 'bowlers'=>[], 'runs'=>, 'wkts'=>, 'score'=>, 'legal'=>]
        $runs = 0;
        $wkts = 0;
        $legal = 0;
        $cur = ['bowler' => null, 'runs' => 0, 'mixed' => false];
        $bowlerHistory = [];
        $blocked = null;
        $lastToken = null;
        $lastOverIdx = null;
        $partnership = ['runs' => 0, 'balls' => 0];

        $reg = function (?int $id) use (&$batters) {
            if ($id && ! isset($batters[$id])) {
                $batters[$id] = ['id' => $id, 'runs' => 0, 'balls' => 0, 'fours' => 0, 'sixes' => 0, 'out' => null, 'bowler' => null, 'fielder' => null];
            }
        };

        foreach ($events as $e) {
            $overIdx = intdiv($legal, 6);
            $lastOverIdx = $overIdx;
            $extra = $e->extra_type;
            $bat = (int) $e->runs_bat;
            $er = (int) $e->extra_runs;
            $sid = (int) $e->striker_id;
            $bid = (int) $e->bowler_id;

            $reg($sid);
            $reg((int) $e->non_striker_id ?: null);

            if (! isset($bowlers[$bid])) {
                $bowlers[$bid] = ['id' => $bid, 'balls' => 0, 'runs' => 0, 'wkts' => 0, 'maidens' => 0, 'wides' => 0, 'noballs' => 0];
            }

            $bowlerHistory = array_values(array_filter($bowlerHistory, fn ($x) => $x !== $bid));
            $bowlerHistory[] = $bid;

            $isLegal = ! in_array($extra, ['wd', 'nb'], true);
            $total = 0;
            $charged = 0;

            switch ($extra) {
                case 'wd':
                    $total = 1 + $er;
                    $charged = $total;
                    $extras['wides'] += $total;
                    $bowlers[$bid]['wides'] += $total;
                    break;
                case 'nb':
                    $total = 1 + $bat;
                    $charged = $total;
                    $extras['no_balls'] += 1;
                    $bowlers[$bid]['noballs'] += 1;
                    break;
                case 'bye':
                    $total = $er;
                    $extras['byes'] += $er;
                    break;
                case 'lb':
                    $total = $er;
                    $extras['leg_byes'] += $er;
                    break;
                default:
                    $total = $bat;
                    $charged = $bat;
            }

            if ($extra !== 'wd') {
                $batters[$sid]['balls']++;
            }
            if (in_array($extra, [null, 'nb'], true) && $bat > 0) {
                $batters[$sid]['runs'] += $bat;
                if ($bat === 4) {
                    $batters[$sid]['fours']++;
                } elseif ($bat === 6) {
                    $batters[$sid]['sixes']++;
                }
            }

            $bowlers[$bid]['runs'] += $charged;
            if ($isLegal) {
                $bowlers[$bid]['balls']++;
            }

            $runs += $total;
            $partnership['runs'] += $total;
            if ($isLegal) {
                $partnership['balls']++;
            }

            // maiden tracking
            if ($cur['bowler'] === null) {
                $cur['bowler'] = $bid;
            } elseif ($cur['bowler'] !== $bid) {
                $cur['mixed'] = true;
            }
            $cur['runs'] += $charged;

            if ($e->is_wicket) {
                $wkts++;
                $outId = (int) ($e->out_id ?: $sid);
                $reg($outId);
                $type = (string) $e->wicket_type;
                $batters[$outId]['out'] = $type;
                $credit = in_array($type, self::BOWLER_CREDIT, true);
                $batters[$outId]['bowler'] = $credit ? $bid : null;
                $batters[$outId]['fielder'] = in_array($type, ['caught', 'stumped', 'run out'], true) ? ($e->fielder_id ?: null) : null;
                if ($credit) {
                    $bowlers[$bid]['wkts']++;
                }
                $afterLegal = $legal + ($isLegal ? 1 : 0);
                $fow[] = [
                    'player_id' => $outId,
                    'score' => $runs,
                    'wicket_no' => $wkts,
                    'over' => self::oversText($afterLegal),
                ];
                $partnership = ['runs' => 0, 'balls' => 0];
            }

            // token for the over strip
            $token = self::token($extra, $bat, $er, (bool) $e->is_wicket);
            $overs[$overIdx] ??= ['tokens' => [], 'bowlers' => [], 'batters' => [], 'runs' => 0, 'wkts' => 0, 'score' => '', 'legal' => 0];
            $overs[$overIdx]['tokens'][] = $token;
            $overs[$overIdx]['bowlers'][$bid] = true;
            $overs[$overIdx]['batters'][$sid] = true;
            $overs[$overIdx]['runs'] += $total;
            $overs[$overIdx]['wkts'] += $e->is_wicket ? 1 : 0;
            $overs[$overIdx]['score'] = $runs . '-' . $wkts;
            $lastToken = $token;

            if ($isLegal) {
                $legal++;
                $overs[$overIdx]['legal'] = ($overs[$overIdx]['legal'] ?? 0) + 1;

                if ($legal % 6 === 0) {
                    if (! $cur['mixed'] && $cur['runs'] === 0 && $cur['bowler'] !== null) {
                        $bowlers[$cur['bowler']]['maidens']++;
                    }
                    $blocked = $bid;
                    $cur = ['bowler' => null, 'runs' => 0, 'mixed' => false];
                }
            }

            if ($legal % 6 !== 0 || ! $isLegal) {
                $blocked = null;
            }
        }

        // blocked bowler only matters while a fresh over is about to start
        if ($legal === 0 || $legal % 6 !== 0) {
            $blocked = null;
        }

        return [
            'runs' => $runs,
            'wkts' => $wkts,
            'legal' => $legal,
            'overs_text' => self::oversText($legal),
            'batters' => $batters,
            'bowlers' => $bowlers,
            'extras' => $extras + ['total' => array_sum($extras)],
            'fow' => $fow,
            'overs' => $overs,
            'last_over_idx' => $lastOverIdx,
            'blocked_bowler' => $blocked,
            'bowler_history' => $bowlerHistory,
            'partnership' => $partnership,
            'count' => $events->count(),
        ];
    }

    private static function token(?string $extra, int $bat, int $er, bool $wicket): array
    {
        $w = $wicket ? 'W' : '';

        switch ($extra) {
            case 'wd':
                $n = 1 + $er;

                return ['t' => ($n > 1 ? $n : '') . 'wd' . ($w ? '+W' : ''), 'c' => 'wd'];
            case 'nb':
                return ['t' => ($bat > 0 ? $bat : '') . 'nb' . ($w ? '+W' : ''), 'c' => 'nb'];
            case 'bye':
                return ['t' => $er . 'b' . ($w ? '+W' : ''), 'c' => 'b'];
            case 'lb':
                return ['t' => $er . 'lb' . ($w ? '+W' : ''), 'c' => 'lb'];
        }

        if ($wicket) {
            return ['t' => ($bat > 0 ? $bat : '') . 'W', 'c' => 'w'];
        }

        return ['t' => (string) $bat, 'c' => $bat === 0 ? 'dot' : 'r' . $bat];
    }

    // ------------------------------------------------------------------ persistence

    /** Rebuild the scorecard tables + snapshot after any change. */
    public static function touch(CricketMatch $match, MatchLiveState $st): void
    {
        $match = $match->fresh() ?? $match;
        $st->refresh();

        $sidesWithEvents = MatchLiveBall::where('match_id', $match->id)->distinct()->pluck('side')->all();
        $names = Player::pluck('name', 'id');
        $replays = [];

        foreach (['rcb', 'opponent'] as $side) {
            $events = MatchLiveBall::where('match_id', $match->id)->where('side', $side)->orderBy('seq')->get();
            $replays[$side] = self::replay($events);

            if (in_array($side, $sidesWithEvents, true) || ($side === $st->batting_side && ($st->striker_id || $st->non_striker_id))) {
                self::writeScorecard($match, $st, $side, $replays[$side], $events, $names);
            }
        }

        $st->version = (int) $st->version + 1;
        $st->snapshot = json_encode(self::buildSnapshot($match->fresh(), $st, $replays), JSON_UNESCAPED_UNICODE);
        $st->save();
    }

    private static function writeScorecard(CricketMatch $match, MatchLiveState $st, string $side, array $r, Collection $events, $names): void
    {
        MatchPlayerStat::where('match_id', $match->id)->where('side', $side)->delete();

        $order = $r['batters'];
        if ($side === $st->batting_side) {
            foreach ([$st->striker_id, $st->non_striker_id] as $id) {
                if ($id && ! isset($order[$id])) {
                    $order[$id] = ['id' => $id, 'runs' => 0, 'balls' => 0, 'fours' => 0, 'sixes' => 0, 'out' => null, 'bowler' => null, 'fielder' => null];
                }
            }
        }

        $i = 0;
        foreach ($order as $b) {
            MatchPlayerStat::create([
                'match_id' => $match->id,
                'player_id' => $b['id'],
                'name' => (string) $names->get($b['id']),
                'side' => $side,
                'stat_type' => 'batting',
                'sort_order' => $i++,
                'runs' => $b['runs'],
                'balls' => $b['balls'],
                'fours' => $b['fours'],
                'sixes' => $b['sixes'],
                'dismissal' => $b['out'] ?: 'not out',
                'bowler_id' => $b['bowler'],
                'fielder_id' => $b['fielder'],
            ]);
        }

        $i = 0;
        foreach ($r['bowlers'] as $bw) {
            MatchPlayerStat::create([
                'match_id' => $match->id,
                'player_id' => $bw['id'],
                'name' => (string) $names->get($bw['id']),
                'side' => $side,
                'stat_type' => 'bowling',
                'sort_order' => $i++,
                'overs' => self::oversText($bw['balls']),
                'balls' => $bw['balls'],
                'maidens' => $bw['maidens'],
                'runs' => $bw['runs'],
                'wickets' => $bw['wkts'],
                'wides' => $bw['wides'],
                'noballs' => $bw['noballs'],
            ]);
        }

        MatchExtra::updateOrCreate(
            ['match_id' => $match->id, 'side' => $side],
            [
                'byes' => $r['extras']['byes'],
                'leg_byes' => $r['extras']['leg_byes'],
                'wides' => $r['extras']['wides'],
                'no_balls' => $r['extras']['no_balls'],
                'total' => $r['extras']['total'],
            ]
        );

        MatchFallOfWicket::where('match_id', $match->id)->where('side', $side)->delete();
        foreach ($r['fow'] as $n => $f) {
            MatchFallOfWicket::create([
                'match_id' => $match->id,
                'side' => $side,
                'player_id' => $f['player_id'],
                'name' => (string) $names->get($f['player_id']),
                'score' => (string) $f['score'],
                'wicket_no' => $f['wicket_no'],
                'over' => $f['over'],
                'sort_order' => $n,
            ]);
        }

        MatchCommentary::where('match_id', $match->id)->where('side', $side)->delete();
        foreach ($r['overs'] as $idx => $o) {
            $complete = $o['legal'] >= 6;
            $bowlerNames = collect(array_keys($o['bowlers']))->map(fn ($id) => (string) $names->get($id))->filter()->implode(' & ');
            $batterNames = collect(array_keys($o['batters'] ?? []))->map(fn ($id) => (string) $names->get($id))->filter()->values()->all();
            $batterText = count($batterNames) > 1
                ? implode(', ', array_slice($batterNames, 0, -1)) . ' & ' . end($batterNames)
                : ($batterNames[0] ?? '');
            $desc = trim($bowlerNames . ($batterText !== '' ? ' to ' . $batterText : ''));

            MatchCommentary::create([
                'match_id' => $match->id,
                'side' => $side,
                'over_number' => $complete ? ($idx + 1) . '.0' : $idx . '.' . $o['legal'],
                'score_at' => $o['score'],
                'ball_number' => (string) $o['legal'],
                'ball_per_run' => implode(' ', array_column($o['tokens'], 't')),
                'description' => $desc,
                'sort_order' => $idx,
            ]);
        }

        $scoreCol = $side === 'rcb' ? 'rcb_score' : 'opponent_score';
        $oversCol = $side === 'rcb' ? 'rcb_overs' : 'opponent_overs';
        $extrasCol = $side === 'rcb' ? 'rcb_extras' : 'opponent_extras';

        $match->update([
            $scoreCol => $r['runs'] . '-' . $r['wkts'],
            $oversCol => $r['overs_text'],
            $extrasCol => $r['extras']['total'],
        ]);
    }

    private static function playerBrief(?int $id, array $stats = []): ?array
    {
        if (! $id) {
            return null;
        }

        static $cache = [];
        $cache[$id] ??= Player::find($id);
        $p = $cache[$id];

        if (! $p) {
            return null;
        }

        return [
            'id' => $p->id,
            'name' => $p->name,
            'name_bn' => $p->name_bn,
            'photo' => $p->photo_url,
        ] + $stats;
    }

    public static function buildSnapshot(CricketMatch $match, MatchLiveState $st, array $replays): array
    {
        $side = $st->batting_side;
        $r = $replays[$side];
        $maxBalls = $st->max_overs * 6;

        $batter = function (?int $id, bool $strike) use ($r) {
            if (! $id) {
                return ['id' => null, 'empty' => true, 'strike' => $strike];
            }
            $b = $r['batters'][$id] ?? ['runs' => 0, 'balls' => 0, 'fours' => 0, 'sixes' => 0];

            return (self::playerBrief($id, [
                'runs' => $b['runs'],
                'balls' => $b['balls'],
                'fours' => $b['fours'],
                'sixes' => $b['sixes'],
                'sr' => $b['balls'] > 0 ? number_format($b['runs'] * 100 / $b['balls'], 1) : '0.0',
                'strike' => $strike,
            ]) ?? ['id' => null, 'empty' => true, 'strike' => $strike]);
        };

        $bowlerBrief = function (?int $id) use ($r) {
            if (! $id) {
                return null;
            }
            $bw = $r['bowlers'][$id] ?? ['balls' => 0, 'runs' => 0, 'wkts' => 0, 'maidens' => 0];

            return self::playerBrief($id, [
                'overs' => self::oversText($bw['balls']),
                'runs' => $bw['runs'],
                'wkts' => $bw['wkts'],
                'maidens' => $bw['maidens'],
                'wides' => $bw['wides'] ?? 0,
                'noballs' => $bw['noballs'] ?? 0,
                'econ' => $bw['balls'] > 0 ? number_format($bw['runs'] * 6 / $bw['balls'], 2) : '0.00',
            ]);
        };

        $bowler = $bowlerBrief($st->bowler_id ? (int) $st->bowler_id : null);

        // the bowler who bowled before the current one (or who has just finished an over)
        $prevId = null;
        foreach (array_reverse($r['bowler_history'] ?? []) as $hid) {
            if ($hid && (int) $hid !== (int) $st->bowler_id) {
                $prevId = (int) $hid;
                break;
            }
        }
        $prevBowler = $bowlerBrief($prevId);

        $overIdx = $r['last_over_idx'];
        $over = $overIdx === null ? ['no' => 1, 'tokens' => []] : ['no' => $overIdx + 1, 'tokens' => $r['overs'][$overIdx]['tokens']];

        $crr = $r['legal'] > 0 ? number_format($r['runs'] * 6 / $r['legal'], 2) : null;

        $need = null;
        if ((int) $st->innings_no === 2 && $st->target) {
            $needRuns = max(0, $st->target - $r['runs']);
            $ballsLeft = max(0, $maxBalls - $r['legal']);
            $need = [
                'runs' => $needRuns,
                'balls' => $ballsLeft,
                'rrr' => $ballsLeft > 0 ? number_format($needRuns * 6 / $ballsLeft, 2) : null,
            ];
        }

        $over_ = self::inningsOver($st, $r);

        if ($r['count'] === 0 && ! $st->striker_id) {
            $status = ['type' => 'idle'];
        } elseif ((int) $st->innings_no === 2 && $st->target) {
            if ($r['runs'] >= $st->target) {
                $status = ['type' => 'chased', 'wkts_left' => max(0, 10 - $r['wkts'])];
            } elseif ($over_) {
                $status = ['type' => 'defended', 'by' => $st->target - 1 - $r['runs']];
            } else {
                $status = ['type' => 'need', 'runs' => $need['runs'], 'balls' => $need['balls']];
            }
        } elseif ($over_) {
            $status = ['type' => 'break', 'target' => $r['runs'] + 1];
        } else {
            $status = ['type' => 'batting'];
        }

        $teams = [];
        foreach (['rcb', 'opponent'] as $s) {
            $score = $s === 'rcb' ? $match->rcb_score : $match->opponent_score;
            $ov = $s === 'rcb' ? $match->rcb_overs : $match->opponent_overs;
            $has = $replays[$s]['count'] > 0 || $s === $side;
            $teams[$s] = [
                'score' => $has && $score ? $score : null,
                'overs' => $has && $ov ? $ov : null,
            ];
        }

        return [
            'match_id' => $match->id,
            'version' => (int) $st->version + 1,
            'batting_side' => $side,
            'innings_no' => (int) $st->innings_no,
            'max_overs' => (int) $st->max_overs,
            'target' => $st->target ? (int) $st->target : null,
            'teams' => $teams,
            'batters' => [$batter($st->striker_id, true), $batter($st->non_striker_id, false)],
            'bowler' => $bowler,
            'prev_bowler' => $prevBowler,
            'over' => $over,
            'crr' => $crr,
            'need' => $need,
            'status' => $status,
            'note' => $st->note,
            'innings_over' => $over_,
            'partnership' => $r['partnership'],
            'blocked_bowler' => $r['blocked_bowler'],
            'wkts' => $r['wkts'],
        ];
    }

    /** Snapshot for display – always safe to call. */
    public static function snapshotFor(CricketMatch $match): array
    {
        try {
            $st = MatchLiveState::where('match_id', $match->id)->first();

            if ($st && $st->snapshot) {
                $snap = json_decode($st->snapshot, true);
                if (is_array($snap)) {
                    return $snap;
                }
            }
        } catch (\Throwable $e) {
            // live tables not created yet – fall back to the plain score below
        }

        return [
            'match_id' => $match->id,
            'version' => 0,
            'batting_side' => 'rcb',
            'innings_no' => 1,
            'target' => null,
            'teams' => [
                'rcb' => ['score' => $match->rcb_score, 'overs' => $match->rcb_overs],
                'opponent' => ['score' => $match->opponent_score, 'overs' => $match->opponent_overs],
            ],
            'batters' => [],
            'bowler' => null,
            'over' => ['no' => 1, 'tokens' => []],
            'crr' => null,
            'need' => null,
            'status' => ['type' => 'idle'],
            'note' => null,
            'innings_over' => false,
        ];
    }

    /** Full data for the admin console. */
    public static function consoleData(CricketMatch $match): array
    {
        $st = self::state($match);

        if (! $st->snapshot) {
            self::touch($match, $st);
            $st->refresh();
        }

        $side = $st->batting_side;
        $events = MatchLiveBall::where('match_id', $match->id)->where('side', $side)->orderBy('seq')->get();
        $r = self::replay($events);
        $names = Player::pluck('name', 'id');

        $fmt = fn ($list) => $list->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'jersey' => $p->jersey_number])->values()->all();
        $bowlSide = self::other($side);

        $out = [];
        foreach ($r['batters'] as $id => $b) {
            if ($b['out']) {
                $out[] = $id;
            }
        }

        $recent = $events->sortByDesc('seq')->take(10)->map(function ($e) use ($names) {
            $tok = self::token($e->extra_type, (int) $e->runs_bat, (int) $e->extra_runs, (bool) $e->is_wicket);

            return [
                'seq' => $e->seq,
                'token' => $tok,
                'text' => ($names->get($e->bowler_id) ?: '?') . ' → ' . ($names->get($e->striker_id) ?: '?')
                    . ($e->is_wicket ? ' · ' . strtoupper((string) $e->wicket_type) : ''),
            ];
        })->values()->all();

        $suggest = self::suggestResult($match);

        return [
            'snapshot' => json_decode($st->snapshot, true),
            'state' => [
                'batting_side' => $side,
                'innings_no' => (int) $st->innings_no,
                'striker_id' => $st->striker_id,
                'non_striker_id' => $st->non_striker_id,
                'bowler_id' => $st->bowler_id,
                'max_overs' => (int) $st->max_overs,
                'target' => $st->target,
                'note' => $st->note,
                'has_events' => MatchLiveBall::where('match_id', $match->id)->exists(),
                'has_manual' => MatchPlayerStat::where('match_id', $match->id)->exists(),
                'toss_side' => $match->toss_winner_id
                    ? ((int) $match->toss_winner_id === (int) $match->home_team_id ? 'rcb' : ((int) $match->toss_winner_id === (int) $match->opponent_team_id ? 'opponent' : null))
                    : null,
                'toss_elected' => $match->toss_elected,
                'status' => $match->status,
            ],
            'batters' => $fmt(self::sidePlayers($match, $side)),
            'bowlers' => $fmt(self::sidePlayers($match, $bowlSide)),
            'out_ids' => $out,
            'blocked_bowler' => $r['blocked_bowler'],
            'recent' => $recent,
            'suggest' => $suggest,
            'totals' => ['runs' => $r['runs'], 'wkts' => $r['wkts'], 'overs' => $r['overs_text']],
        ];
    }
}
