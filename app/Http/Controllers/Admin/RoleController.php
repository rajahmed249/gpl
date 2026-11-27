<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->get('search', ''));
        $limit = in_array((int) $request->get('limit', 10), [10, 25, 50, 100]) ? (int) $request->get('limit', 10) : 10;

        $query = Role::withCount('users');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('name_bn', 'like', "%{$search}%");
            });
        }

        $roles = $query->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($limit)
            ->appends($request->query());

        return view('backend.roles.index', [
            'roles' => $roles,
            'filterSearch' => $search,
            'filterLimit' => $limit,
        ]);
    }

    public function create()
    {
        return view('backend.roles.form', [
            'role' => new Role(),
            'permissions' => Permission::orderBy('sort_order')->orderBy('id')->get(),
            'selectedPermissions' => [],
        ]);
    }

    public function store(Request $request)
    {
        $role = Role::create($this->validated($request));
        $role->permissions()->sync($request->input('permissions', []));

        return redirect()->route('admin.roles.index')->with('success', __('site.admin.saved'));
    }

    public function edit(Role $role)
    {
        return view('backend.roles.form', [
            'role' => $role,
            'permissions' => Permission::orderBy('sort_order')->orderBy('id')->get(),
            'selectedPermissions' => $role->permissions()->pluck('permissions.id')->all(),
        ]);
    }

    public function update(Request $request, Role $role)
    {
        $role->update($this->validated($request));
        $role->permissions()->sync($request->input('permissions', []));

        return redirect()->route('admin.roles.index')->with('success', __('site.admin.saved'));
    }

    public function destroy(Role $role)
    {
        $role->delete();

        return redirect()->route('admin.roles.index')->with('success', __('site.admin.deleted'));
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'name_bn' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer'],
        ]);
    }
}
