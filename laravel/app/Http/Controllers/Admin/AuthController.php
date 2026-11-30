<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ActorType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminLoginRequest;
use App\Http\Requests\Admin\ChangePasswordRequest;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\LoginThrottle;
use App\Services\Auth\PermissionService;
use App\Services\Auth\StaffSessions;
use App\Services\Staff\UserService;
use App\Support\RateLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/** Back-office sign in, sign out, "who am I" and password change (spec 03). */
final class AuthController extends Controller
{
    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly UserService $users,
        private readonly AuditLogger $audit,
        private readonly PermissionService $permissions,
        private readonly LoginThrottle $loginThrottle,
    ) {}

    public function showLogin(): View
    {
        return view('admin.auth.login');
    }

    public function login(AdminLoginRequest $request): RedirectResponse
    {
        $credentials = [
            'user_identifier' => $request->validated('user_identifier'),
            'password' => $request->validated('password'),
            'is_active' => true,
        ];

        // Unknown user ID, wrong password and a disabled account all end here with
        // the same message, so the form never says which one it was (§11.2).
        if (! Auth::guard('admin')->attempt($credentials)) {
            $this->audit->append([
                'entity_type' => 'auth',
                'action' => 'auth_failure',
                'new_value' => ['surface' => 'admin_login'],
                'actor_type' => ActorType::SYSTEM,
            ]);

            return back()
                ->withInput($request->only('user_identifier'))
                ->withErrors(['credentials' => 'Invalid user ID or password.']);
        }

        // A new session id at login, so an id known before login never becomes a signed-in one.
        $request->session()->regenerate();
        $this->sessions->markLogin($request);
        $this->loginThrottle->clearAccount('admin-login', RateLimits::counterKeys('admin-login', $request));

        $user = $request->user('admin');
        $this->users->update($user->id, ['last_login_at' => now()]);
        $this->audit->append([
            'entity_type' => 'user',
            'entity_id' => $user->id,
            'action' => 'admin_login',
            'actor_user_id' => $user->id,
            'actor_type' => ActorType::USER,
        ]);

        return $user->must_change_password
            ? redirect()->route('admin.password.edit')
            : redirect()->intended(route('admin.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->sessions->endCurrent($request);

        return redirect()->route('admin.login')->with('status', 'You have been signed out.');
    }

    /** The same profile every admin view receives as $currentStaff. */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user('admin');

        return response()->json(['data' => [
            'id' => $user->id,
            'userIdentifier' => $user->user_identifier,
            'role' => $user->role->value,
            'isSystemAdmin' => $user->is_system_admin,
            'mustChangePassword' => $user->must_change_password,
            'permissions' => $this->permissions->effectiveKeys($user),
        ]]);
    }

    public function editPassword(Request $request): View
    {
        return view('admin.auth.change-password', ['forced' => $request->user('admin')->must_change_password]);
    }

    public function updatePassword(ChangePasswordRequest $request): RedirectResponse
    {
        $user = $request->user('admin');

        $this->users->update($user->id, [
            'password_hash' => Hash::make($request->validated('new_password')),
            'must_change_password' => false,
        ]);

        // New session id, and every other session of this account is ended (§11.7).
        $request->session()->regenerate();
        $this->sessions->revokeAll($user->id, $request->session()->getId());

        $this->audit->append([
            'entity_type' => 'user',
            'entity_id' => $user->id,
            'action' => 'password_changed', // the password itself is never recorded
            'actor_user_id' => $user->id,
            'actor_type' => ActorType::USER,
        ]);

        return redirect()->route('admin.dashboard')->with('status', 'Your password has been changed.');
    }
}
