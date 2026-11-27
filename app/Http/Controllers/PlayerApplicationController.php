<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\PlayerApplication;
use App\Models\TeamApplication;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PlayerApplicationController extends Controller
{
    public function create(Request $request)
    {
        $tab = in_array($request->query('tab'), ['player', 'team'], true) ? $request->query('tab') : 'player';

        if (! $request->query('tab') && $request->session()->has('errors')) {
            $teamFields = ['team_name', 'short_name', 'captain_name', 'player_count', 'village', 'district_id', 'thana_id', 'color'];
            $errors = $request->session()->get('errors');

            foreach ($teamFields as $field) {
                if ($errors->has($field)) {
                    $tab = 'team';
                    break;
                }
            }
        }

        return view('frontend.be-a-player.create', [
            'activeTab' => $tab,
            'districts' => Location::where('type', 'district')->where('status', 1)->orderBy('name')->get(),
            'thanas' => Location::where('type', 'thana')->where('status', 1)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:30'],
            'email' => ['required', 'email', 'max:255'],
            'dob' => ['required', 'date'],
            'preferred_role' => ['nullable', 'string', 'max:50'],
            'origin' => ['required', 'string', 'in:Local,Foreign'],
            'jersey_size' => ['nullable', 'string', 'max:20'],
            'message' => ['nullable', 'string', 'max:2000'],
            'present_village' => ['nullable', 'string', 'max:255'],
            'present_district_id' => ['nullable', 'integer', 'exists:locations,id'],
            'present_thana_id' => ['nullable', 'integer', 'exists:locations,id'],
            'present_post_office' => ['nullable', 'string', 'max:255'],
            'permanent_village' => ['nullable', 'string', 'max:255'],
            'permanent_district_id' => ['nullable', 'integer', 'exists:locations,id'],
            'permanent_thana_id' => ['nullable', 'integer', 'exists:locations,id'],
            'permanent_post_office' => ['nullable', 'string', 'max:255'],
            'nationality' => ['nullable', 'string', 'max:50'],
            'religion' => ['nullable', 'string', 'max:50'],
            'blood_group' => ['nullable', 'string', 'max:10'],
            'height' => ['nullable', 'string', 'max:20'],
            'facebook_id' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'image', 'max:4096'],
        ]);

        $validated['age'] = \Carbon\Carbon::parse($validated['dob'])->age;

        if ($request->boolean('same_as_present')) {
            foreach (['village', 'district_id', 'thana_id', 'post_office'] as $field) {
                $validated['permanent_' . $field] = $validated['present_' . $field] ?? null;
            }
        }

        if ($request->hasFile('photo') && $request->file('photo')->isValid()) {
            $file = $request->file('photo');
            $filename = 'application_' . time() . '_' . Str::random(6) . '.' . $file->getClientOriginalExtension();
            $file->move(public_path('uploads/applications'), $filename);
            $validated['photo'] = 'uploads/applications/' . $filename;
        }

        PlayerApplication::create($validated);

        return redirect()
            ->route('registration.index', ['tab' => 'player'])
            ->with('success', __('site.be_a_player_page.success'))
            ->with('registration_tab', 'player');
    }

    public function storeTeam(Request $request)
    {
        $validated = $request->validate([
            'team_name' => ['required', 'string', 'max:255'],
            'short_name' => ['nullable', 'string', 'max:30'],
            'captain_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'village' => ['required', 'string', 'max:255'],
            'district_id' => ['required', 'integer', 'exists:locations,id'],
            'thana_id' => ['nullable', 'integer', 'exists:locations,id'],
            'player_count' => ['nullable', 'integer', 'min:1', 'max:40'],
            'color' => ['nullable', 'string', 'max:50'],
            'message' => ['nullable', 'string', 'max:2000'],
            'logo' => ['nullable', 'image', 'max:4096'],
        ]);

        if ($request->hasFile('logo') && $request->file('logo')->isValid()) {
            $file = $request->file('logo');
            $filename = 'team_' . time() . '_' . Str::random(6) . '.' . $file->getClientOriginalExtension();
            $file->move(public_path('uploads/applications'), $filename);
            $validated['logo'] = 'uploads/applications/' . $filename;
        }

        TeamApplication::create($validated);

        return redirect()
            ->route('registration.index', ['tab' => 'team'])
            ->with('success', __('site.be_a_player_page.team_success'))
            ->with('registration_tab', 'team');
    }
}
