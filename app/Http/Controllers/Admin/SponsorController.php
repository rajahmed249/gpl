<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Sponsor;
use Illuminate\Http\Request;

class SponsorController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->get('search', ''));
        $limit = in_array((int) $request->get('limit', 10), [10, 25, 50, 100]) ? (int) $request->get('limit', 10) : 10;

        $query = Sponsor::query();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('name_bn', 'like', "%{$search}%")
                    ->orWhere('website', 'like', "%{$search}%");
            });
        }

        return view('backend.sponsors.index', [
            'sponsors' => $query->orderBy('sort_order')->orderBy('id')->paginate($limit)->appends($request->query()),
            'filterSearch' => $search,
            'filterLimit' => $limit,
        ]);
    }

    public function create()
    {
        return view('backend.sponsors.form', ['sponsor' => new Sponsor()]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['logo'] = $this->upload($request);

        Sponsor::create($data);

        return redirect()->route('admin.sponsors.index')->with('success', __('site.admin.saved'));
    }

    public function edit(Sponsor $sponsor)
    {
        return view('backend.sponsors.form', ['sponsor' => $sponsor]);
    }

    public function update(Request $request, Sponsor $sponsor)
    {
        $data = $this->validated($request);
        $data['logo'] = $this->upload($request) ?? $sponsor->logo;

        $sponsor->update($data);

        return redirect()->route('admin.sponsors.index')->with('success', __('site.admin.saved'));
    }

    public function destroy(Sponsor $sponsor)
    {
        $sponsor->delete();

        return redirect()->route('admin.sponsors.index')->with('success', __('site.admin.deleted'));
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'name_bn' => ['nullable', 'string', 'max:255'],
            'website' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer'],
        ]);
    }

    private function upload(Request $request): ?string
    {
        if (! $request->hasFile('logo') || ! $request->file('logo')->isValid()) {
            return null;
        }

        $file = $request->file('logo');
        $filename = 'sponsor_' . time() . '.' . $file->getClientOriginalExtension();
        $file->move(public_path('uploads/sponsors'), $filename);

        return 'uploads/sponsors/' . $filename;
    }
}
