<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CricketMatch;
use App\Models\Team;
use App\Models\Tournament;
use App\Support\XlsxWriter;
use Illuminate\Http\Request;

class MatchController extends Controller
{
    public function index(Request $request)
    {
        $status = (string) $request->get('status', '');
        $limit = in_array((int) $request->get('limit', 10), [10, 25, 50, 100]) ? (int) $request->get('limit', 10) : 10;

        $tournamentId = (int) $request->get('tournament', 0);

        $matches = $this->filteredQuery($request)
            ->with(['tournament', 'homeTeam', 'opponentTeam'])
            ->paginate($limit)
            ->appends($request->query());

        return view('backend.matches.index', [
            'matches' => $matches,
            'filterSearch' => trim((string) $request->get('search', '')),
            'filterStatus' => $status,
            'filterTournament' => $tournamentId,
            'filterLimit' => $limit,
            'tournaments' => Tournament::orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function export(Request $request)
    {
        $matches = $this->filteredQuery($request)->with(['homeTeam', 'opponentTeam'])->get();

        $rows = $matches->map(fn ($match) => [
            $match->id,
            $match->match_number,
            $match->match_name,
            $match->display_home_name,
            $match->display_opponent_name,
            $match->venue,
            $match->match_date?->format('d M Y'),
            $match->match_date?->format('h:i A'),
            __('site.' . $match->status),
            $match->rcb_score,
            $match->rcb_overs,
            $match->opponent_score,
            $match->opponent_overs,
            $match->result_text,
        ])->all();

        return XlsxWriter::download(
            'matches-' . now()->format('Ymd-His') . '.xlsx',
            ['ID', 'Match No', 'Match Name', 'Home Team', 'Opponent', 'Venue', 'Date', 'Time', 'Status', 'Home Score', 'Home Overs', 'Opponent Score', 'Opponent Overs', 'Result'],
            $rows,
            'Matches'
        );
    }

    private function filteredQuery(Request $request)
    {
        $search = trim((string) $request->get('search', ''));
        $status = (string) $request->get('status', '');
        $tournamentId = (int) $request->get('tournament', 0);

        $query = CricketMatch::query();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('opponent_name', 'like', "%{$search}%")
                    ->orWhere('opponent_name_bn', 'like', "%{$search}%")
                    ->orWhere('venue', 'like', "%{$search}%")
                    ->orWhereHas('homeTeam', fn ($team) => $team->where('name', 'like', "%{$search}%"));
            });
        }

        if (in_array($status, ['upcoming', 'completed', 'live', 'abandoned'])) {
            $query->where('status', $status);
        }

        if ($tournamentId > 0) {
            $query->where('tournament_id', $tournamentId);
        }

        return $query->orderByDesc('match_number')->orderByDesc('match_date');
    }

    public function create()
    {
        $rcbTeam = Team::where('is_rcb', 1)->first();

        return view('backend.matches.form', [
            'match' => new CricketMatch(),
            'teams' => Team::orderBy('sort_order')->orderBy('id')->get(),
            'allTeams' => $this->allTeams($rcbTeam),
            'tournaments' => Tournament::orderBy('sort_order')->orderBy('id')->get(),
            'tournamentTeams' => $this->tournamentTeams(),
            'rcbTeam' => $rcbTeam,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['match_number'] = (int) CricketMatch::max('match_number') + 1;
        $data['opponent_logo'] = optional(Team::find($data['opponent_team_id'] ?? null))->logo;

        $match = CricketMatch::create($data);

        return redirect()->route('admin.matches.index')->with('success', __('site.admin.saved'));
    }

    public function edit(CricketMatch $match)
    {
        $rcbTeam = Team::where('is_rcb', 1)->first();
        $tournamentTeams = $this->tournamentTeams();

        if ($match->tournament_id) {
            $list = $tournamentTeams[$match->tournament_id] ?? [];

            if ($match->opponent_team_id && ! in_array((int) $match->opponent_team_id, array_column($list, 'id'))) {
                $opponent = $match->opponentTeam ?: Team::find($match->opponent_team_id);

                if ($opponent) {
                    $tournamentTeams[$match->tournament_id][] = ['id' => $opponent->id, 'name' => $opponent->name];
                }
            }
        }

        return view('backend.matches.form', [
            'match' => $match,
            'teams' => Team::orderBy('sort_order')->orderBy('id')->get(),
            'allTeams' => $this->allTeams($rcbTeam),
            'tournaments' => Tournament::orderBy('sort_order')->orderBy('id')->get(),
            'tournamentTeams' => $tournamentTeams,
            'rcbTeam' => $rcbTeam,
        ]);
    }

    public function update(Request $request, CricketMatch $match)
    {
        $data = $this->validated($request);
        $data['opponent_logo'] = optional(Team::find($data['opponent_team_id'] ?? null))->logo
            ?? $match->opponent_logo;

        $match->update($data);

        return redirect()->route('admin.matches.index')->with('success', __('site.admin.saved'));
    }

    public function destroy(CricketMatch $match)
    {
        $match->delete();

        return redirect()->route('admin.matches.index')->with('success', __('site.admin.deleted'));
    }

    private function allTeams(?Team $rcbTeam): array
    {
        return Team::orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn ($team) => ! ($rcbTeam && (int) $team->id === (int) $rcbTeam->id))
            ->map(fn ($team) => ['id' => $team->id, 'name' => $team->name])
            ->values()
            ->all();
    }

    private function tournamentTeams(): array
    {
        return Tournament::with(['teams' => fn ($q) => $q->where('status', 1)->orderBy('name')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn ($tournament) => [
                $tournament->id => $tournament->teams
                    ->map(fn ($team) => ['id' => $team->id, 'name' => $team->name])
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'tournament_id' => ['nullable', 'integer', 'exists:tournaments,id'],
            'match_name' => ['nullable', 'string', 'max:255'],
            'home_team_id' => ['required', 'integer', 'exists:teams,id'],
            'opponent_team_id' => ['required', 'integer', 'exists:teams,id', 'different:home_team_id'],
            'venue' => ['required', 'string', 'max:255'],
            'match_date' => ['required', 'date'],
            'match_time' => ['nullable', 'date_format:H:i'],
            'status' => ['required', 'in:upcoming,live,completed,abandoned,cancelled'],
            'match_info' => ['nullable', 'string'],
        ]);

        if (! empty($data['opponent_team_id'])) {
            $team = Team::find($data['opponent_team_id']);

            if ($team) {
                $data['opponent_name'] = $team->name;
                $data['opponent_name_bn'] = $team->name_bn;
                $data['opponent_short_name'] = $team->short_name;
            }
        }

        if (! empty($data['match_time'])) {
            $data['match_date'] = $data['match_date'] . ' ' . $data['match_time'];
        } else {
            unset($data['match_time']);
        }

        return $data;
    }
}
