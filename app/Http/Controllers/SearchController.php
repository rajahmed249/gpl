<?php

namespace App\Http\Controllers;

use App\Models\CricketMatch;
use App\Models\GalleryPhoto;
use App\Models\NewsPost;
use App\Models\Player;
use App\Models\Sponsor;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function live(Request $request)
    {
        $query = trim((string) $request->query('q', ''));

        if ($query === '') {
            return response()->json($this->emptyResults());
        }

        $results = $this->search($query);

        return response()->json([
            'players' => $results['players']->take(5)->map(fn ($p) => [
                'url' => route('players.profile', $p),
                'name' => $p->display_name,
                'role' => $p->display_role,
                'photo' => $p->photo_url,
            ])->values(),
            'teams' => $results['teams']->take(4)->map(fn ($t) => [
                'url' => route('teams.profile', $t->slug),
                'name' => $t->display_name,
                'short_name' => $t->short_name,
                'logo' => $t->logo_url,
            ])->values(),
            'matches' => $results['matches']->take(5)->map(fn ($m) => [
                'url' => route('scoreboard.show', $m->public_slug),
                'label' => __('site.match') . ' ' . $m->match_number . ' ' . __('site.vs') . ' ' . $m->display_opponent_name,
                'date' => $m->match_date?->format('d M Y'),
            ])->values(),
            'news' => $results['news']->take(4)->map(fn ($n) => [
                'url' => route('news.show', $n),
                'title' => $n->display_title,
                'date' => $n->published_at?->format('d M Y'),
            ])->values(),
            'gallery' => $results['gallery']->take(3)->map(fn ($g) => [
                'url' => $g->type === 'video' ? route('pages.gallery-videos') : route('pages.gallery'),
                'title' => $g->display_title,
                'date' => $g->display_date,
            ])->values(),
            'sponsors' => $results['sponsors']->take(3)->map(fn ($s) => [
                'url' => route('sponsors.index'),
                'name' => $s->display_name,
            ])->values(),
            'pages' => array_slice($results['pages'], 0, 3),
        ]);
    }

    public function __invoke(Request $request)
    {
        $query = trim((string) $request->query('q'));

        $results = $query === '' ? $this->emptyResults() : $this->search($query);

        return view('frontend.search.results', ['query' => $query] + $results);
    }

    private function search(string $query): array
    {
        $players = Player::query()
            ->where('frontend_show', 1)
            ->where(function (Builder $q) use ($query) {
                $this->applyLike($q, ['name', 'name_bn', 'short_name', 'role'], $query);

                $roles = collect(['batsman', 'bowler', 'all_rounder', 'wicketkeeper'])
                    ->filter(fn ($role) => mb_stripos(__('site.roles.' . $role, [], 'en'), $query) !== false
                        || mb_stripos(__('site.roles.' . $role, [], 'bn'), $query) !== false);

                if ($roles->isNotEmpty()) {
                    $q->orWhereIn('role', $roles);
                }
            })
            ->orderByDesc('is_captain')
            ->orderByDesc('is_vice_captain')
            ->orderBy('name')
            ->take(24)
            ->get();

        $teams = Team::query()
            ->where('status', 1)
            ->where(function (Builder $q) use ($query) {
                $this->applyLike($q, ['name', 'name_bn', 'short_name', 'short_name_bn', 'location'], $query);
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->take(24)
            ->get();

        $matches = CricketMatch::query()
            ->with('opponentTeam')
            ->where(function (Builder $q) use ($query) {
                $this->applyLike($q, [
                    'match_name',
                    'opponent_name',
                    'opponent_name_bn',
                    'opponent_short_name',
                    'venue',
                    'match_info',
                ], $query);

                $q->orWhereHas('tournament', function (Builder $t) use ($query) {
                    $this->applyLike($t, ['name', 'name_bn', 'season'], $query);
                });

                if (ctype_digit($query)) {
                    $q->orWhere('match_number', (int) $query);
                }
            })
            ->orderByDesc('match_date')
            ->take(24)
            ->get();

        $news = NewsPost::query()
            ->where(function (Builder $q) use ($query) {
                $this->applyLike($q, ['title', 'title_bn', 'excerpt', 'excerpt_bn', 'content', 'content_bn'], $query);
            })
            ->orderByDesc('published_at')
            ->take(24)
            ->get();

        $gallery = GalleryPhoto::query()
            ->where(function (Builder $q) use ($query) {
                $this->applyLike($q, ['title', 'title_bn'], $query);
            })
            ->orderByDesc('date')
            ->take(24)
            ->get();

        $sponsors = Sponsor::query()
            ->where(function (Builder $q) use ($query) {
                $this->applyLike($q, ['name', 'name_bn'], $query);
            })
            ->orderBy('sort_order')
            ->take(24)
            ->get();

        return [
            'players' => $players,
            'teams' => $teams,
            'matches' => $matches,
            'news' => $news,
            'gallery' => $gallery,
            'sponsors' => $sponsors,
            'pages' => $this->matchingPages($query),
        ];
    }

    private function applyLike(Builder $query, array $columns, string $term): void
    {
        $query->where(function (Builder $q) use ($columns, $term) {
            foreach ($columns as $column) {
                $q->orWhere($column, 'like', '%' . $term . '%');
            }
        });
    }

    private function matchingPages(string $query): array
    {
        $pages = [
            ['url' => route('home'), 'labels' => $this->labels('site.nav.home')],
            ['url' => route('pages.about'), 'labels' => $this->labels('site.nav.about')],
            ['url' => route('pages.gallery'), 'labels' => $this->labels('site.nav.gallery', 'site.gallery.photo_gallery')],
            ['url' => route('pages.gallery-videos'), 'labels' => $this->labels('site.gallery.video_gallery')],
            ['url' => route('news.index'), 'labels' => $this->labels('site.nav.news')],
            ['url' => route('fixtures.index'), 'labels' => $this->labels('site.nav.fixtures')],
            ['url' => route('players.index'), 'labels' => $this->labels('site.nav.players')],
            ['url' => route('pages.teams'), 'labels' => $this->labels('site.nav.team', 'site.teams_page.title')],
            ['url' => route('pages.points-table'), 'labels' => $this->labels('site.nav.points_table', 'site.points_table.title')],
            ['url' => route('pages.records'), 'labels' => $this->labels('site.nav.records')],
            ['url' => route('sponsors.index'), 'labels' => $this->labels('site.our_sponsors')],
            ['url' => route('registration.index'), 'labels' => $this->labels('site.be_a_player')],
            ['url' => route('pages.contact'), 'labels' => $this->labels('site.nav.contact')],
        ];

        $needle = mb_strtolower($query);

        $matches = [];

        foreach ($pages as $page) {
            foreach ($page['labels'] as $locale => $label) {
                if ($label !== '' && mb_stripos(mb_strtolower($label), $needle) !== false) {
                    $matches[] = ['url' => $page['url'], 'title' => $page['labels'][app()->getLocale()] ?? reset($page['labels'])];

                    break;
                }
            }
        }

        return array_slice($matches, 0, 8);
    }

    private function labels(string ...$keys): array
    {
        $labels = [];

        foreach (['en', 'bn'] as $locale) {
            foreach ($keys as $key) {
                $text = __($key, [], $locale);
                if ($text !== $key) {
                    $labels[$locale] = $text;

                    break;
                }
            }
            $labels[$locale] = $labels[$locale] ?? '';
        }

        return $labels;
    }

    private function emptyResults(): array
    {
        return [
            'players' => collect(),
            'teams' => collect(),
            'matches' => collect(),
            'news' => collect(),
            'gallery' => collect(),
            'sponsors' => collect(),
            'pages' => [],
        ];
    }
}
