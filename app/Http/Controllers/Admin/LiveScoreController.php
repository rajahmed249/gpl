<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CricketMatch;
use App\Support\LiveScore;
use Illuminate\Http\Request;

class LiveScoreController extends Controller
{
    public function __construct()
    {
        LiveScore::ensureTables();
    }

    public function index()
    {
        $matches = CricketMatch::with(['homeTeam', 'opponentTeam'])
            ->whereIn('status', ['live', 'upcoming'])
            ->orderByRaw("CASE WHEN status = 'live' THEN 0 ELSE 1 END")
            ->orderBy('match_date')
            ->orderBy('match_number')
            ->get();

        return view('backend.scoreboards.live-index', ['matches' => $matches]);
    }

    public function console(CricketMatch $match)
    {
        $match->loadMissing(['homeTeam', 'opponentTeam']);

        return view('backend.scoreboards.live', [
            'match' => $match,
            'data' => LiveScore::consoleData($match),
        ]);
    }

    public function state(CricketMatch $match)
    {
        return $this->reply($match, ['ok' => true]);
    }

    public function start(Request $request, CricketMatch $match)
    {
        $data = $request->validate([
            'batting_side' => ['required', 'in:rcb,opponent'],
            'max_overs' => ['nullable', 'integer', 'min:1', 'max:50'],
            'toss_side' => ['nullable', 'in:rcb,opponent'],
            'toss_elected' => ['nullable', 'in:bat,bowl'],
        ]);

        LiveScore::setup(
            $match,
            $data['batting_side'],
            isset($data['max_overs']) ? (int) $data['max_overs'] : null,
            $data['toss_side'] ?? null,
            $data['toss_elected'] ?? null
        );

        return $this->reply($match, ['ok' => true]);
    }

    public function ball(Request $request, CricketMatch $match)
    {
        $in = $request->validate([
            'runs' => ['nullable', 'integer', 'min:0', 'max:7'],
            'extra' => ['nullable', 'in:wd,nb,bye,lb'],
            'wicket' => ['nullable', 'boolean'],
            'wicket_type' => ['nullable', 'string', 'max:20'],
            'out' => ['nullable', 'in:striker,non_striker'],
            'fielder_id' => ['nullable', 'integer'],
            'comment' => ['nullable', 'string', 'max:250'],
            'token' => ['nullable', 'string', 'max:64'],
        ]);

        if ($match->status !== 'live') {
            $match->update(['status' => 'live']);
        }

        return $this->reply($match, LiveScore::addBall($match, $in));
    }

    public function undo(CricketMatch $match)
    {
        return $this->reply($match, LiveScore::undo($match));
    }

    public function crease(Request $request, CricketMatch $match)
    {
        $in = $request->validate([
            'striker_id' => ['nullable', 'integer'],
            'non_striker_id' => ['nullable', 'integer'],
            'bowler_id' => ['nullable', 'integer'],
        ]);

        return $this->reply($match, LiveScore::setCrease($match, $request->only(array_keys($in))));
    }

    public function swap(CricketMatch $match)
    {
        LiveScore::swapStrike($match);

        return $this->reply($match, ['ok' => true]);
    }

    public function toss(Request $request, CricketMatch $match)
    {
        $data = $request->validate([
            'toss_side' => ['nullable', 'in:rcb,opponent'],
            'toss_elected' => ['nullable', 'in:bat,bowl'],
        ]);

        LiveScore::setToss($match, $data['toss_side'] ?? null, $data['toss_elected'] ?? null);

        return $this->reply($match, ['ok' => true]);
    }

    public function note(Request $request, CricketMatch $match)
    {
        LiveScore::setNote($match, $request->input('note'));

        return $this->reply($match, ['ok' => true]);
    }

    public function innings(CricketMatch $match)
    {
        return $this->reply($match, LiveScore::startSecondInnings($match));
    }

    public function finish(Request $request, CricketMatch $match)
    {
        $data = $request->validate([
            'result_text' => ['nullable', 'string', 'max:255'],
            'winner_team_id' => ['nullable', 'integer'],
            'player_of_match_id' => ['nullable', 'integer'],
        ]);

        LiveScore::finish(
            $match,
            $data['result_text'] ?? null,
            ! empty($data['winner_team_id']) ? (int) $data['winner_team_id'] : null,
            ! empty($data['player_of_match_id']) ? (int) $data['player_of_match_id'] : null
        );

        return $this->reply($match->fresh(), ['ok' => true, 'finished' => true]);
    }

    private function reply(CricketMatch $match, array $result)
    {
        $payload = ['ok' => (bool) ($result['ok'] ?? false), 'data' => LiveScore::consoleData($match->fresh())];

        if (! $payload['ok']) {
            $key = $result['error'] ?? 'generic';
            $payload['error'] = __('site.live_score.err_' . $key);
        }

        if (! empty($result['finished'])) {
            $payload['finished'] = true;
        }

        return response()->json($payload, 200);
    }
}
