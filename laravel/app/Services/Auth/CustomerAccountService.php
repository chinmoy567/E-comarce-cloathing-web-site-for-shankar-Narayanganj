<?php

namespace App\Services\Auth;

use App\Enums\AccountType;
use App\Enums\ActorType;
use App\Enums\AreaUnitType;
use App\Enums\OtpPurpose;
use App\Enums\UserRole;
use App\Enums\WardUnitType;
use App\Exceptions\Conflict;
use App\Exceptions\ValidationFailed;
use App\Mail\CustomerCodeMail;
use App\Models\Customer;
use App\Models\EmailVerificationToken;
use App\Models\OneTimeCode;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Customers\CustomerService;
use App\Services\Staff\UserService;
use App\Support\CustomerAddress;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Customer account business rules (spec 08, 02-customer §2.1, §2.5, §2.6, §2.9.8).
 * Controllers stay thin; every rule that tests must pin lives here.
 */
final class CustomerAccountService
{
    public function __construct(
        private readonly CustomerService $customers,
        private readonly UserService $users,
        private readonly OtpService $otp,
        private readonly CustomerSessions $sessions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * §2.1: phone + password only. A guest record is never absorbed here (§2.9.8 step 5).
     *
     * @throws Conflict GUEST_RECORD_EXISTS | PHONE_ALREADY_REGISTERED
     */
    public function register(string $phone, string $password): User
    {
        $phone = Phone::normalize($phone);

        return DB::transaction(function () use ($phone, $password) {
            $existing = $this->customers->findByPhone($phone);
            if ($existing?->account_type === AccountType::GUEST) {
                throw Conflict::withCode('GUEST_RECORD_EXISTS', 'An order was placed with this phone number. Verify an order number to claim your account.');
            }
            if ($existing !== null || $this->users->findByPhone($phone) !== null) {
                throw Conflict::withCode('PHONE_ALREADY_REGISTERED', 'An account with this phone number already exists.');
            }

            // Profile fields are completed later (§2.2); empty strings are the "not filled in yet" placeholders.
            $customer = $this->customers->upsertByPhone('', $phone, null, new CustomerAddress(
                '', '', AreaUnitType::UPAZILA, '', WardUnitType::UNION, '', '', null,
            ), AccountType::REGISTERED);

            try {
                $user = $this->users->create(UserRole::CUSTOMER, Hash::make($password), [
                    'phone_number' => $phone,
                    'customer_id' => $customer->id,
                ]);
            } catch (Conflict) {
                // A concurrent registration for the same number won the unique key.
                throw Conflict::withCode('PHONE_ALREADY_REGISTERED', 'An account with this phone number already exists.');
            }

            $this->audit->append([
                'entity_type' => 'user', 'entity_id' => $user->id, 'action' => 'customer_registered',
                'actor_user_id' => $user->id, 'actor_type' => ActorType::USER,
            ]);

            return $user;
        });
    }

    /**
     * §2.9.8: claim the guest history of this phone by proving a matching Order Number for it.
     * The existing customers row is reused; no order row is touched.
     *
     * @throws ValidationFailed when the phone and order number do not match
     */
    public function claimGuest(string $phone, string $orderNumber, string $password): User
    {
        $phone = Phone::normalize($phone);

        return DB::transaction(function () use ($phone, $orderNumber, $password) {
            $customer = Customer::query()->where('phone_number', $phone)->lockForUpdate()->first();
            $proven = $customer !== null && $customer->account_type === AccountType::GUEST
                && DB::table('orders')->where('customer_id', $customer->id)
                    ->where('order_number', Str::upper(trim($orderNumber)))->exists();

            // Same answer whether the phone is unknown, not a guest, or the order number is someone else's.
            if (! $proven) {
                throw new ValidationFailed('We could not verify this phone number and order number.', [
                    ['field' => 'order_number', 'message' => 'We could not verify this phone number and order number.'],
                ]);
            }

            $user = $this->users->create(UserRole::CUSTOMER, Hash::make($password), [
                'phone_number' => $phone,
                'customer_id' => $customer->id,
            ]);
            $this->customers->promoteToRegistered($customer->id);

            $this->audit->append([
                'entity_type' => 'user', 'entity_id' => $user->id, 'action' => 'guest_claimed',
                'actor_user_id' => $user->id, 'actor_type' => ActorType::USER,
            ]);

            return $user;
        });
    }

    /** §2.5 steps 2-4. Returns nothing: no caller can tell whether a code went out. */
    public function requestPasswordReset(string $email): void
    {
        $user = $this->customerByVerifiedEmail($email);
        if ($user === null) {
            return;
        }

        $code = $this->otp->issue($user, OtpPurpose::PASSWORD_RESET, $email);
        if ($code !== null) {
            Mail::to($email)->send(new CustomerCodeMail('Password reset code', 'Use this code to reset your password.', $code));
        }
    }

    /**
     * §2.5 steps 5-6: returns a single-use reset grant for the session, or null.
     *
     * @return array{code_id: string, user_id: string, expires_at: int}|null
     */
    public function verifyPasswordResetCode(string $email, string $code): ?array
    {
        $user = $this->customerByVerifiedEmail($email);
        $row = $user === null ? null : $this->otp->verify($user, OtpPurpose::PASSWORD_RESET, $email, $code);
        if ($row === null) {
            return null;
        }

        return ['code_id' => $row->id, 'user_id' => $user->id, 'expires_at' => now()->addMinutes((int) config('frabrilike.otp.ttl_minutes'))->getTimestamp()];
    }

    /** §2.5 steps 7-9. Spends the grant once, sets the password, ends every session of the account. */
    public function resetPassword(mixed $grant, string $newPassword): bool
    {
        if (! is_array($grant) || ($grant['expires_at'] ?? 0) < now()->getTimestamp()) {
            return false;
        }

        return DB::transaction(function () use ($grant, $newPassword) {
            // Atomic: of two racing resets only one wins the grant.
            $spent = OneTimeCode::query()->whereKey($grant['code_id'])->where('user_id', $grant['user_id'])
                ->whereNotNull('consumed_at')->whereNull('grant_spent_at')->update(['grant_spent_at' => now()]);
            if ($spent !== 1) {
                return false;
            }

            $this->users->update($grant['user_id'], ['password_hash' => Hash::make($newPassword)]);
            $this->sessions->revokeAll($grant['user_id']);
            $this->audit->append([
                'entity_type' => 'user', 'entity_id' => $grant['user_id'], 'action' => 'password_reset',
                'actor_user_id' => $grant['user_id'], 'actor_type' => ActorType::USER,
            ]);

            return true;
        });
    }

    public function changePassword(User $user, string $newPassword, ?string $keepSessionId): void
    {
        $this->users->update($user->id, ['password_hash' => Hash::make($newPassword)]);
        $this->sessions->revokeAll($user->id, $keepSessionId);
        $this->audit->append([
            'entity_type' => 'user', 'entity_id' => $user->id, 'action' => 'password_changed',
            'actor_user_id' => $user->id, 'actor_type' => ActorType::USER,
        ]);
    }

    /** §2.6 name only; the address goes through CustomerService::updateAddress. */
    public function updateName(User $user, string $fullName): void
    {
        Customer::query()->whereKey($user->customer_id)->update(['full_name' => $fullName]);
    }

    /**
     * Phone change step 1: needs the current password and a verified email on file.
     *
     * @throws Conflict NO_VERIFICATION_CHANNEL | PHONE_IN_USE
     * @throws ValidationFailed wrong current password
     */
    public function requestPhoneChange(User $user, string $currentPassword, string $newPhone): void
    {
        $this->assertPasswordIs($user, $currentPassword);
        $newPhone = Phone::normalize($newPhone);
        $this->assertPhoneFree($newPhone);

        if ($user->email === null || $user->email_verified_at === null) {
            throw Conflict::withCode('NO_VERIFICATION_CHANNEL', 'Add and verify an email address first, or ask our support team to change your number.');
        }

        $code = $this->otp->issue($user, OtpPurpose::PHONE_VERIFICATION, $newPhone);
        if ($code !== null) {
            Mail::to($user->email)->send(new CustomerCodeMail('Confirm your new phone number', 'Use this code to change your '.config('site.name').' number to '.$newPhone.'.', $code));
        }
    }

    /** Phone change step 2: the password again, the code, and a number nobody holds. */
    public function confirmPhoneChange(User $user, string $currentPassword, string $newPhone, string $code): bool
    {
        $this->assertPasswordIs($user, $currentPassword);
        $newPhone = Phone::normalize($newPhone);

        return DB::transaction(function () use ($user, $newPhone, $code) {
            $this->assertPhoneFree($newPhone);
            if ($this->otp->verify($user, OtpPurpose::PHONE_VERIFICATION, $newPhone, $code) === null) {
                return false;
            }
            $this->movePhone($user, $newPhone);
            $this->audit->append([
                'entity_type' => 'user', 'entity_id' => $user->id, 'action' => 'customer_phone_changed',
                'actor_user_id' => $user->id, 'actor_type' => ActorType::USER,
            ]);

            return true;
        });
    }

    /** §2.6 for a customer with no email: an Admin/Manager with customer.update does it, and it is audited. */
    public function changePhoneByStaff(User $actor, string $customerId, string $newPhone): void
    {
        $newPhone = Phone::normalize($newPhone);

        DB::transaction(function () use ($actor, $customerId, $newPhone) {
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
            $user = User::query()->where('customer_id', $customer->id)->firstOrFail();
            $old = $customer->phone_number;
            $this->assertPhoneFree($newPhone);
            $this->movePhone($user, $newPhone);
            $this->audit->append([
                'entity_type' => 'customer', 'entity_id' => $customer->id, 'action' => 'customer_phone_changed_by_staff',
                'previous_value' => ['phone_number' => $old], 'new_value' => ['phone_number' => $newPhone],
                'actor_user_id' => $actor->id, 'actor_type' => ActorType::USER,
            ]);
        });
    }

    /** Email change step 1: nothing is written to the account until the link is opened. */
    public function requestEmailChange(User $user, string $newEmail): void
    {
        $token = Str::random(48);
        EmailVerificationToken::query()->where('user_id', $user->id)->whereNull('consumed_at')->delete();
        EmailVerificationToken::query()->create([
            'user_id' => $user->id,
            'new_email' => mb_strtolower($newEmail),
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHours((int) config('frabrilike.otp.email_link_hours')),
        ]);

        Mail::to($newEmail)->send(new CustomerCodeMail('Confirm your email address', 'Open this link to confirm your email address.', null, route('account.email.verify', $token)));
    }

    /** Email change step 2. A second use of the same link does nothing. */
    public function confirmEmail(string $token): bool
    {
        return DB::transaction(function () use ($token) {
            $row = EmailVerificationToken::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if ($row === null || $row->consumed_at !== null || $row->expires_at->isPast()) {
                return false;
            }
            $row->consumed_at = now();
            $row->save();

            $this->users->update($row->user_id, ['email' => $row->new_email, 'email_verified_at' => now()]);
            $customerId = User::query()->whereKey($row->user_id)->value('customer_id');
            Customer::query()->whereKey($customerId)->update(['email' => $row->new_email]);

            return true;
        });
    }

    private function movePhone(User $user, string $newPhone): void
    {
        $this->users->update($user->id, ['phone_number' => $newPhone]);
        Customer::query()->whereKey($user->customer_id)->update(['phone_number' => $newPhone]);
    }

    /** The new number must not exist on any customer row, guest or registered (it would absorb that history). */
    private function assertPhoneFree(string $phone): void
    {
        if (Customer::query()->where('phone_number', $phone)->exists() || User::query()->where('phone_number', $phone)->exists()) {
            throw Conflict::withCode('PHONE_IN_USE', 'This phone number is already in use.');
        }
    }

    private function assertPasswordIs(User $user, string $password): void
    {
        if (! Hash::check($password, $user->password_hash)) {
            throw new ValidationFailed('The current password is not correct.', [
                ['field' => 'current_password', 'message' => 'The current password is not correct.'],
            ]);
        }
    }

    /** Only a CONFIRMED email may receive a recovery code (an unconfirmed one could be an attacker's). */
    private function customerByVerifiedEmail(string $email): ?User
    {
        return User::query()->where('role', UserRole::CUSTOMER->value)->where('is_active', true)
            ->where('email', mb_strtolower(trim($email)))->whereNotNull('email_verified_at')->first();
    }
}
