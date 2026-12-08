<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Backoffice accounts. Central admins only. */
class UserController extends Controller
{
    public function index()
    {
        return response()->json([
            'data' => User::with('branch')->orderBy('name')->get()->map->toAccount(),
        ]);
    }

    public function show(User $user)
    {
        return response()->json(['data' => $user->load('branch')->toAccount()]);
    }

    public function store(Request $request)
    {
        $user = User::create($this->validated($request));

        return response()->json(['data' => $user->toAccount()], 201);
    }

    public function update(Request $request, User $user)
    {
        $data = $this->validated($request, $user);

        // Keeps at least one central admin: nobody can take the role from themselves.
        abort_if(
            $user->is($request->user()) && $data['branch_id'] !== $user->branch_id,
            422,
            'Cabang akun sendiri tidak bisa diubah.'
        );

        $user->update($data);

        // A new password ends the sessions opened with the old one.
        if (isset($data['password']) && ! $user->is($request->user())) {
            $user->tokens()->delete();
        }

        return response()->json(['data' => $user->toAccount()]);
    }

    public function destroy(Request $request, User $user)
    {
        abort_if($user->is($request->user()), 422, 'Akun sendiri tidak bisa dihapus.');

        $user->tokens()->delete();
        $user->delete();

        return response()->noContent();
    }

    protected function validated(Request $request, ?User $user = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user)],
            'password' => [$user ? 'nullable' : 'required', Password::min(8)],
            'branch_id' => ['present', 'nullable', 'integer', 'exists:branches,id'],
        ]);

        if (empty($data['password'])) {
            unset($data['password']);
        }

        $data['branch_id'] = $data['branch_id'] === null ? null : (int) $data['branch_id'];

        return $data;
    }
}
