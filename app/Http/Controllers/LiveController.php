<?php

namespace App\Http\Controllers;

use App\Models\CricketMatch;
use App\Models\MatchLiveState;
use App\Support\LiveScore;
use Illuminate\Http\Request;

class LiveController extends Controller
{
    /**
     * Lightweight polling endpoint used by the home page, fixtures page and scoreboard page.
     * It returns HTTP 304 (via ETag) when nothing has changed, so it is cheap to poll every few seconds.
     */
    public function feed(Request $request)
    {
        $matches = CricketMatch::query()->where('status', 'live')->orderBy('match_date')->orderBy('match_number')->get(['id', 'updated_at']);
        try {
            $versions = MatchLiveState::whereIn('match_id', $matches->pluck('id'))->pluck('version', 'match_id');
        } catch (\Throwable $e) {
            $versions = collect(); // live tables not created yet
        }

        $sig = $matches->map(fn ($m) => $m->id . ':' . ($versions[$m->id] ?? 0) . ':' . $m->updated_at?->timestamp)->implode('|');

        $response = response()->json([]);
        $response->setEtag(md5($sig . '|' . app()->getLocale()));
        $response->headers->set('Cache-Control', 'no-cache, must-revalidate');
        $response->headers->set('Vary', 'Cookie');

        if ($response->isNotModified($request)) {
            return $response;
        }

        $cards = [];
        $loaded = CricketMatch::with(['homeTeam', 'opponentTeam'])->whereIn('id', $matches->pluck('id'))->get()->keyBy('id');

        foreach ($matches as $m) {
            $match = $loaded[$m->id];
            $snap = LiveScore::snapshotFor($match);
            $cards[$m->id] = [
                'v' => (int) ($versions[$m->id] ?? 0),
                'html' => view('frontend.partials.live-card', ['match' => $match, 'snap' => $snap])->render(),
            ];
        }

        $response->setData(['ids' => $matches->pluck('id')->all(), 'cards' => $cards]);

        return $response;
    }
}
