<?php

namespace App\Http\Controllers;

use App\Models\CricketMatch;
use App\Models\NewsPost;
use App\Models\Player;
use App\Models\Slider;
use App\Models\Sponsor;
use App\Models\Team;
use App\Support\LiveScore;

class HomeController extends Controller
{
    public function index()
    {
        $players = Player::query()
            ->where('frontend_show', 1)
            ->orderByDesc('is_captain')
            ->orderByDesc('is_vice_captain')
            ->orderBy('id');

        if (($rcbTeam = Team::where('is_rcb', 1)->first())) {
            $players->where('team_id', $rcbTeam->id);
        }

        return view('frontend.home', [
            'sliders' => Slider::query()->where('is_active', 1)->orderBy('sort_order')->orderBy('id')->get(),
            'liveMatches' => CricketMatch::with(['homeTeam', 'opponentTeam'])->live()->get(),
            'latestResults' => CricketMatch::with(['homeTeam', 'opponentTeam'])->completed()->take(3)->get(),
            'upcomingMatches' => CricketMatch::with(['homeTeam', 'opponentTeam'])->upcoming()->take(3)->get(),
            'latestNews' => NewsPost::orderByDesc('published_at')->take(3)->get(),
            'players' => $players->take(12)->get(),
            'teams' => array_slice(\App\Support\TeamDirectory::build(), 0, 10),
            'sponsors' => Sponsor::orderBy('sort_order')->get(),
        ]);
    }
}
