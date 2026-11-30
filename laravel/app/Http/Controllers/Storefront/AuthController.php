<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\ActorType;
use App\Exceptions\AppException;
use App\Exceptions\Unauthorized;
use App\Exceptions\ValidationFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\ClaimGuestRequest;
use App\Http\Requests\Customer\ForgotPasswordRequest;
use App\Http\Requests\Customer\LoginRequest;
use App\Http\Requests\Customer\RegisterRequest;
use App\Http\Requests\Customer\ResetPasswordRequest;
use App\Http\Requests\Customer\VerifyOtpRequest;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CustomerAccountService;
use App\Services\Auth\CustomerSessions;
use App\Services\Auth\LoginThrottle;
use App\Services\Cart\CartService;
use App\Support\Phone;
use App\Support\RateLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Customer register, login, logout, password recovery and guest claim (spec 08).
 * Reached only from the profile icon; checkout never links here (02-customer §2).
 */
final class AuthController extends Controller
{
    private const GRANT_KEY = 'customer_reset_grant';

    private const RECOVERY_STATUS = 'If that email belongs to an account with a confirmed email address, a code has been sent. It expires in 10 minutes.';

    public function __construct(
        private readonly CustomerAccountService $accounts,
        private readonly CustomerSessions $sessions,
        private readonly LoginThrottle $loginThrottle,
        private readonly AuditLogger $audit,
        private readonly CartService $carts,
    ) {}

    public function showRegister(): View
    {
        return view('storefront.auth.register');
    }

    public function register(RegisterRequest $request): RedirectResponse|JsonResponse
    {
        try {
            $user = $this->accounts->register($request->validated('phone_number'), $request->validated('password'));
        } catch (AppException $e) {
            return $this->failWith($request, $e, 'phone_number');
        }

        return $this->signIn($request, $user, true);
    }

    public function showLogin(): View
    {
        return view('storefront.auth.login');
    }

    public function login(LoginRequest $request): RedirectResponse|JsonResponse
    {
        $phone = Phone::normalize($request->validated('phone_number'));

        // Unknown number, guest-only number (no users row), wrong password and a disabled account
        // all end here with the same answer (02-customer §2.5, §2.9.4).
        if (! Auth::guard('customer')->attempt(['phone_number' => $phone, 'password' => $request->validated('password'), 'is_active' => true])) {
            $this->audit->append([
                'entity_type' => 'auth', 'action' => 'auth_failure',
                'new_value' => ['surface' => 'customer_login'], 'actor_type' => ActorType::SYSTEM,
            ]);

            if ($request->expectsJson()) {
                throw Unauthorized::withCode('INVALID_CREDENTIALS', 'Invalid phone number or password.');
            }

            return back()->withInput($request->only('phone_number'))->withErrors(['credentials' => 'Invalid phone number or password.']);
        }

        $this->loginThrottle->clearAccount('customer-login', RateLimits::counterKeys('customer-login', $request));

        return $this->signIn($request, $request->user('customer'), false);
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->sessions->endCurrent($request);

        return redirect()->route('home')->with('status', 'You have been signed out.');
    }

    public function showForgot(): View
    {
        return view('storefront.auth.forgot-password');
    }

    public function forgot(ForgotPasswordRequest $request): RedirectResponse|JsonResponse
    {
        $this->accounts->requestPasswordReset($request->validated('email'));

        // The same answer whether or not the address belongs to an account (02-customer §2.5).
        if ($request->expectsJson()) {
            return response()->json(['requested' => true]);
        }

        return redirect()->route('auth.otp')->withInput($request->only('email'))->with('status', self::RECOVERY_STATUS);
    }

    public function showVerify(): View
    {
        return view('storefront.auth.verify-otp');
    }

    public function verify(VerifyOtpRequest $request): RedirectResponse|JsonResponse
    {
        $grant = $this->accounts->verifyPasswordResetCode($request->validated('email'), $request->validated('code'));

        if ($grant === null) {
            if ($request->expectsJson()) {
                throw ValidationFailed::withCode('INVALID_OR_EXPIRED_CODE', 'That code is invalid or has expired.');
            }

            return back()->withInput($request->only('email'))->withErrors(['code' => 'That code is invalid or has expired. Request a new one if needed.']);
        }

        // Server-side only: the grant cannot be forged or replayed from another browser.
        $request->session()->put(self::GRANT_KEY, $grant);

        return $request->expectsJson() ? response()->json(['verified' => true]) : redirect()->route('auth.reset');
    }

    public function showReset(Request $request): View|RedirectResponse
    {
        if (! $request->session()->has(self::GRANT_KEY)) {
            return redirect()->route('auth.forgot');
        }

        return view('storefront.auth.reset-password');
    }

    public function reset(ResetPasswordRequest $request): RedirectResponse|JsonResponse
    {
        $grant = $request->session()->pull(self::GRANT_KEY);

        if (! $this->accounts->resetPassword($grant, $request->validated('new_password'))) {
            if ($request->expectsJson()) {
                throw ValidationFailed::withCode('INVALID_RESET_GRANT', 'This reset session is no longer valid. Request a new code.');
            }

            return redirect()->route('auth.forgot')->withErrors(['email' => 'This reset session is no longer valid. Request a new code.']);
        }

        return $request->expectsJson()
            ? response()->json(['reset' => true])
            : redirect()->route('auth.login')->with('status', 'Your password has been changed. Sign in with the new password.');
    }

    public function showClaim(): View
    {
        return view('storefront.auth.claim');
    }

    public function claim(ClaimGuestRequest $request): RedirectResponse|JsonResponse
    {
        try {
            $user = $this->accounts->claimGuest(
                $request->validated('phone_number'),
                $request->validated('order_number'),
                $request->validated('password'),
            );
        } catch (AppException $e) {
            return $this->failWith($request, $e, 'order_number');
        }

        return $this->signIn($request, $user, true);
    }

    /** A new session id at sign-in, so an id known before login never becomes a signed-in one. */
    private function signIn(Request $request, User $user, bool $freshAccount): RedirectResponse|JsonResponse
    {
        if ($freshAccount) {
            Auth::guard('customer')->login($user);
        }
        $request->session()->regenerate();

        // The visitor's guest cart joins their account cart (spec 09). A cart problem must never block a sign-in:
        // on failure the guest cart stays intact and is merged at the next sign-in.
        try {
            $this->carts->mergeAnonymousCart($request, $user);
        } catch (\Throwable $e) {
            report($e);
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => ['id' => $user->id]], $freshAccount ? 201 : 200);
        }

        return $freshAccount
            ? redirect()->route('account.home')->with('status', 'Your account is ready. Add your delivery details on the profile page.')
            : redirect()->intended(route('account.home'));
    }

    /** Business refusals re-show the form with the message; API callers get the error envelope. */
    private function failWith(Request $request, AppException $e, string $field): RedirectResponse
    {
        if ($request->expectsJson()) {
            throw $e;
        }

        return back()->withInput($request->only('phone_number'))->withErrors([$field => $e->getMessage()]);
    }
}
