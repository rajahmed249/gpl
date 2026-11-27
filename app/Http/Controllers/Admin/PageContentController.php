<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use Illuminate\Http\Request;

class PageContentController extends Controller
{
    public function about()
    {
        $sections = [];

        foreach ([
            ['key' => 'about_who_text', 'label' => __('site.about.who_we_are'), 'rows' => 6],
            ['key' => 'about_believe_text', 'label' => __('site.about.believe'), 'rows' => 3],
            ['key' => 'about_mission_text', 'label' => __('site.about.mission'), 'rows' => 3],
            ['key' => 'about_vision_text', 'label' => __('site.about.vision'), 'rows' => 3],
            ['key' => 'about_home_text', 'label' => __('site.about.home_ground'), 'rows' => 3],
        ] as $section) {
            $defaultKey = 'site.about.' . preg_replace('/^about_/', '', $section['key']);

            $section['en'] = SiteSetting::get($section['key'], __($defaultKey, [], 'en'));
            $section['bn'] = SiteSetting::get($section['key'] . '_bn', __($defaultKey, [], 'bn'));

            $sections[] = $section;
        }

        return view('backend.pages.about', [
            'sections' => $sections,
            'since' => SiteSetting::get('about_since', '2004'),
        ]);
    }

    public function updateAbout(Request $request)
    {
        $request->validate([
            'about_since' => ['nullable', 'string', 'max:20'],
            'about_who_text' => ['nullable', 'string'],
            'about_who_text_bn' => ['nullable', 'string'],
            'about_believe_text' => ['nullable', 'string'],
            'about_believe_text_bn' => ['nullable', 'string'],
            'about_mission_text' => ['nullable', 'string'],
            'about_mission_text_bn' => ['nullable', 'string'],
            'about_vision_text' => ['nullable', 'string'],
            'about_vision_text_bn' => ['nullable', 'string'],
            'about_home_text' => ['nullable', 'string'],
            'about_home_text_bn' => ['nullable', 'string'],
        ]);

        SiteSetting::set('about_since', $request->input('about_since'));

        foreach ([
            'about_who_text',
            'about_believe_text',
            'about_mission_text',
            'about_vision_text',
            'about_home_text',
        ] as $key) {
            SiteSetting::set($key, $request->input($key));
            SiteSetting::set($key . '_bn', $request->input($key . '_bn'));
        }

        return redirect()->route('admin.pages.about.edit')->with('success', __('site.admin.saved'));
    }

    public function contact()
    {
        return view('backend.pages.contact', [
            'location' => SiteSetting::get('contact_location', 'Goyardoba, Dewanganj, Jamalpur, Bangladesh'),
            'locationBn' => SiteSetting::get('contact_location_bn', 'গোয়ারডোবা, দেওয়ানগঞ্জ, জামালপুর, বাংলাদেশ'),
            'phone' => SiteSetting::get('contact_phone', '+880 1775-781203'),
            'email' => SiteSetting::get('contact_email', 'info@goyardoba.com'),
            'whatsapp' => SiteSetting::get('contact_whatsapp', 'https://wa.me/8801674297522'),
        ]);
    }

    public function updateContact(Request $request)
    {
        $request->validate([
            'contact_location' => ['nullable', 'string'],
            'contact_location_bn' => ['nullable', 'string'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_whatsapp' => ['nullable', 'string', 'max:255'],
        ]);

        foreach ([
            'contact_location',
            'contact_location_bn',
            'contact_phone',
            'contact_email',
            'contact_whatsapp',
        ] as $key) {
            SiteSetting::set($key, $request->input($key));
        }

        return redirect()->route('admin.pages.contact.edit')->with('success', __('site.admin.saved'));
    }
}
