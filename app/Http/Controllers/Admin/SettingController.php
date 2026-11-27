<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function edit()
    {
        return view('backend.settings.form', [
            'protectionEnabled' => SiteSetting::get('content_protection', '1') === '1',
        ]);
    }

    public function updateProtection(Request $request)
    {
        $request->validate([
            'enabled' => ['required', 'in:0,1'],
        ]);

        SiteSetting::set('content_protection', (string) $request->input('enabled'));

        return back()->with('success', __('site.admin.saved'));
    }
}
