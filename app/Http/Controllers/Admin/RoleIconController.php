<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RoleIcon;
use Illuminate\Http\Request;

class RoleIconController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->get('search', ''));
        $limit = in_array((int) $request->get('limit', 10), [10, 25, 50, 100]) ? (int) $request->get('limit', 10) : 10;

        $query = RoleIcon::query();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('name_bn', 'like', "%{$search}%")
                    ->orWhere('icon', 'like', "%{$search}%");
            });
        }

        return view('backend.role_icons.index', [
            'icons' => $query->orderBy('sort_order')->orderBy('id')->paginate($limit)->appends($request->query()),
            'filterSearch' => $search,
            'filterLimit' => $limit,
        ]);
    }

    public function create()
    {
        return view('backend.role_icons.form', ['icon' => new RoleIcon()]);
    }

    public function store(Request $request)
    {
        RoleIcon::create($this->validated($request));

        return redirect()->route('admin.role_icons.index')->with('success', __('site.admin.saved'));
    }

    public function edit(RoleIcon $roleIcon)
    {
        return view('backend.role_icons.form', ['icon' => $roleIcon]);
    }

    public function update(Request $request, RoleIcon $roleIcon)
    {
        $roleIcon->update($this->validated($request));

        return redirect()->route('admin.role_icons.index')->with('success', __('site.admin.saved'));
    }

    public function destroy(RoleIcon $roleIcon)
    {
        $roleIcon->delete();

        return redirect()->route('admin.role_icons.index')->with('success', __('site.admin.deleted'));
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'name_bn' => ['nullable', 'string', 'max:255'],
            'icon' => ['required', 'string', 'max:120'],
            'sort_order' => ['nullable', 'integer'],
        ]);
    }
}
