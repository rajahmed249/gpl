<?php

namespace App\Http\Controllers;

use App\Models\Sponsor;

class SponsorController extends Controller
{
    public function index()
    {
        return view('frontend.sponsors.index', [
            'sponsors' => Sponsor::orderBy('sort_order')->get(),
        ]);
    }
}
