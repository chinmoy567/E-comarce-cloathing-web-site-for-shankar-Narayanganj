<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\AreaUnitType;
use App\Enums\WardUnitType;
use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\ChangeCustomerPasswordRequest;
use App\Http\Requests\Customer\EmailChangeRequest;
use App\Http\Requests\Customer\PhoneChangeConfirmRequest;
use App\Http\Requests\Customer\PhoneChangeRequest;
use App\Http\Requests\Customer\UpdateAddressRequest;
use App\Http\Requests\Customer\UpdateNameRequest;
use App\Models\Customer;
use App\Models\GeoDivision;
use App\Models\User;
use App\Services\Auth\CustomerAccountService;
use App\Services\Customers\CustomerService;
use App\Services\Customers\ProfileCompleteness;
use App\Support\CustomerAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The signed-in customer's own account (spec 08). Every action reads the caller's own record, never a client-supplied id. */
final class AccountController extends Controller
{
    public function __construct(
        private readonly CustomerAccountService $accounts,
        private readonly CustomerService $customers,
    ) {}

    public function home(Request $request): View
    {
        return view('storefront.account.home', $this->profile($request));
    }

    /** The profile the header widgets and Alpine components read. */
    public function me(Request $request): JsonResponse
    {
        $p = $this->profile($request);
        $customer = $p['customer'];

        return response()->json(['data' => [
            'fullName' => $customer->full_name !== '' ? $customer->full_name : null,
            'phoneNumber' => $customer->phone_number,
            'email' => $p['user']->email,
            'emailVerified' => $p['user']->email_verified_at !== null,
            'profileComplete' => $p['completeness']['complete'],
            'missingFields' => $p['completeness']['missingFields'],
        ]]);
    }

    public function profile(Request $request): array
    {
        /** @var User $user */
        $user = $request->user('customer');
        $customer = Customer::query()->findOrFail($user->customer_id);

        return ['user' => $user, 'customer' => $customer, 'completeness' => ProfileCompleteness::evaluate($customer)];
    }

    public function showProfile(Request $request): View
    {
        $divisions = GeoDivision::query()->with('districts:id,division_id,name')->orderBy('name')->get(['id', 'name']);

        return view('storefront.account.profile', $this->profile($request) + [
            'geography' => $divisions->map(fn ($d) => ['name' => $d->name, 'districts' => $d->districts->pluck('name')->sort()->values()])->values(),
            'areaTypes' => AreaUnitType::cases(),
            'wardTypes' => WardUnitType::cases(),
        ]);
    }

    public function updateName(UpdateNameRequest $request): RedirectResponse
    {
        $this->accounts->updateName($request->user('customer'), $request->validated('full_name'));

        return back()->with('status', 'Your name has been saved.');
    }

    public function updateAddress(UpdateAddressRequest $request): RedirectResponse
    {
        $v = $request->validated();
        $this->customers->updateAddress($request->user('customer')->customer_id, new CustomerAddress(
            $v['division'], $v['district'],
            AreaUnitType::from($v['area_unit_type']), $v['area_unit_name'],
            WardUnitType::from($v['ward_unit_type']), $v['ward_unit_name'],
            $v['detailed_address'], $v['postal_code'] ?? null,
        ));

        return back()->with('status', 'Your delivery address has been saved.');
    }

    public function showPassword(): View
    {
        return view('storefront.account.change-password');
    }

    public function updatePassword(ChangeCustomerPasswordRequest $request): RedirectResponse
    {
        // New session id, and every other session of this account is ended (11-security §11.7).
        $request->session()->regenerate();
        $this->accounts->changePassword($request->user('customer'), $request->validated('new_password'), $request->session()->getId());

        return redirect()->route('account.home')->with('status', 'Your password has been changed.');
    }

    public function showPhone(Request $request): View
    {
        return view('storefront.account.phone', $this->profile($request));
    }

    public function requestPhoneChange(PhoneChangeRequest $request): RedirectResponse
    {
        try {
            $this->accounts->requestPhoneChange($request->user('customer'), $request->validated('current_password'), $request->validated('phone_number'));
        } catch (AppException $e) {
            return $this->phoneFailure($request, $e);
        }

        return back()->withInput($request->only('phone_number'))->with('status', 'We emailed a code to your confirmed email address. Enter it below to finish the change.')->with('code_sent', true);
    }

    public function confirmPhoneChange(PhoneChangeConfirmRequest $request): RedirectResponse
    {
        try {
            $ok = $this->accounts->confirmPhoneChange(
                $request->user('customer'), $request->validated('current_password'),
                $request->validated('phone_number'), $request->validated('code'),
            );
        } catch (AppException $e) {
            return $this->phoneFailure($request, $e);
        }

        if (! $ok) {
            return back()->withInput($request->only('phone_number'))->withErrors(['code' => 'That code is invalid or has expired.'])->with('code_sent', true);
        }

        return redirect()->route('account.home')->with('status', 'Your phone number has been changed.');
    }

    public function showEmail(Request $request): View
    {
        return view('storefront.account.email', $this->profile($request));
    }

    public function requestEmailChange(EmailChangeRequest $request): RedirectResponse
    {
        $this->accounts->requestEmailChange($request->user('customer'), $request->validated('email'));

        return back()->with('status', 'We sent a confirmation link to that address. Your email will not change until you open it.');
    }

    /** Token-bearing link from the email. Works signed in or out. */
    public function verifyEmail(Request $request, string $token): RedirectResponse
    {
        $ok = $this->accounts->confirmEmail($token);
        $target = $request->user('customer') !== null ? route('account.home') : route('auth.login');

        return redirect($target)->with($ok ? 'status' : 'error', $ok ? 'Your email address has been confirmed.' : 'That confirmation link is invalid or has expired.');
    }

    /** Old Next.js link shape (?token=). Hands a well-formed token to the current route; anything else goes to the account page. */
    public function legacyVerifyEmail(Request $request): RedirectResponse
    {
        $token = $request->query('token');

        return is_string($token) && preg_match('/^[A-Za-z0-9]{48}$/', $token) === 1
            ? redirect()->route('account.email.verify', ['token' => $token])
            : redirect()->route('account.home');
    }

    /** The old site had a separate addresses page; the address form now lives on the profile page. */
    public function addresses(): RedirectResponse
    {
        return redirect()->route('account.profile');
    }

    /** Business refusals re-show the form with the message; API callers get the error envelope. */
    private function phoneFailure(Request $request, AppException $e): RedirectResponse
    {
        if ($request->expectsJson()) {
            throw $e;
        }

        $field = $e->clientCode() === 'VALIDATION_ERROR' ? 'current_password' : 'phone_number';

        return back()->withInput($request->only('phone_number'))->withErrors([$field => $e->getMessage()]);
    }
}
