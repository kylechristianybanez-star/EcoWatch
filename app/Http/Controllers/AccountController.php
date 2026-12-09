<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Profile and password settings for signed-in users. */
class AccountController extends Controller
{
    public function edit(Request $request)
    {
        $user = $request->user();
        $layout = 'layouts.app';
        if ($user->role === 'cgso') {
            $layout = 'layouts.admin';
        }

        return view('account.edit', [
            'user' => $user,
            'layout' => $layout,
            'barangays' => Barangay::orderBy('name')->get(),
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $rules = [
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => 'nullable|string|max:30',
        ];
        // Only residents may change their barangay.
        if ($user->role === 'resident') {
            $rules['barangay_id'] = 'required|exists:barangays,id';
        }
        $data = $request->validate($rules);
        $user->update($data);

        return back()->with('success', 'Your account details were saved.');
    }

    public function updatePassword(Request $request)
    {
        $user = $request->user();
        $request->validate([
            'current_password' => 'required|string|max:255',
            'password' => 'required|string|min:8|max:255|confirmed|different:current_password',
        ], [
            'current_password.string' => 'The current password must be plain text.',
            'password.different' => 'The new password must be different from the current password.',
        ]);

        if (! Hash::check($request->current_password, $user->password)) {
            return back()->withErrors(['current_password' => 'The current password is not correct.']);
        }

        $user->password = $request->password;
        $user->must_change_password = false;
        // Rotate remember token to invalidate old cookies.
        $user->setRememberToken(Str::random(60));
        $user->save();

        // Sign out other active devices.
        if (config('session.driver') === 'database' && Schema::hasTable('sessions')) {
            DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        return redirect()->route('account.edit')->with('success', 'Your password was changed.');
    }
}
