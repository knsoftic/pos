<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * "My profile" — the signed-in person's own name, phone and password.
 *
 * Anyone who can sign in to a shop gets this, owner or cashier, with no
 * permission check: it only ever touches the caller's own row. Before it
 * existed the only way to change your own password was "Forgot password".
 *
 * The email stays read-only here. It is the login, and for the owner it is the
 * address KN Softic and password resets reach; an owner changes an employee's
 * email under Employees, and an owner's own email is changed by the platform.
 */
class ProfileController extends Controller
{
    public function __construct(protected AuditService $audit) {}

    public function edit(Request $request): View
    {
        return view('app.profile.edit', ['user' => $request->user()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);

        $user = $request->user();
        $user->fill($data)->save();

        return back()->with('success', 'Your details are saved.');
    }

    public function password(Request $request): RedirectResponse
    {
        $request->validateWithBag('password', [
            'current_password' => ['required', 'current_password:web'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], [
            'current_password.current_password' => 'That is not your current password.',
        ]);

        $user = $request->user();
        $user->password = $request->input('password');
        // Ends "remember me" on every other browser; this one stays signed in.
        $user->setRememberToken(null);
        $user->save();

        $request->session()->regenerate();

        $this->audit->log('profile.password_changed', $user, "{$user->name} changed their own password.");

        return back()->with('success', 'Your password is changed.');
    }
}
