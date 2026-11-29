<?php

namespace App\Services\Auth;

use App\Enums\OtpPurpose;
use App\Models\OneTimeCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Email one-time codes (spec 08, 02-customer §2.5): 6 digits from a CSPRNG, only the hash
 * stored, 10 minutes, single use, 3 requests per account per 15 minutes, 5 wrong attempts.
 * Every limit is env-driven (config frabrilike.otp).
 */
final class OtpService
{
    public static function destinationHash(string $destination): string
    {
        return hash('sha256', mb_strtolower(trim($destination)));
    }

    /**
     * Issues a new code and returns the plaintext (for the email only), or null when the
     * account is over its request budget. The caller answers the same way either way.
     */
    public function issue(User $user, OtpPurpose $purpose, string $destination): ?string
    {
        $window = now()->subMinutes((int) config('frabrilike.otp.request_window_minutes'));
        $recent = OneTimeCode::query()->where('user_id', $user->id)->where('purpose', $purpose->value)
            ->where('created_at', '>=', $window)->count();
        if ($recent >= (int) config('frabrilike.otp.max_requests')) {
            return null;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($user, $purpose, $destination, $code) {
            // One live code per account and purpose: the new one supersedes the old.
            OneTimeCode::query()->where('user_id', $user->id)->where('purpose', $purpose->value)
                ->whereNull('consumed_at')->whereNull('invalidated_at')
                ->update(['invalidated_at' => now()]);

            OneTimeCode::query()->create([
                'purpose' => $purpose->value,
                'user_id' => $user->id,
                'destination_hash' => self::destinationHash($destination),
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes((int) config('frabrilike.otp.ttl_minutes')),
            ]);
        });

        return $code;
    }

    /**
     * Checks a code. Returns the consumed row on success, null for every failure
     * (unknown, expired, used, wrong, out of attempts) so callers cannot tell them apart.
     */
    public function verify(User $user, OtpPurpose $purpose, string $destination, string $code): ?OneTimeCode
    {
        return DB::transaction(function () use ($user, $purpose, $destination, $code) {
            $row = OneTimeCode::query()->where('user_id', $user->id)->where('purpose', $purpose->value)
                ->whereNull('consumed_at')->whereNull('invalidated_at')->lockForUpdate()->first();

            if ($row === null || $row->expires_at->isPast()
                || ! hash_equals($row->destination_hash, self::destinationHash($destination))) {
                return null;
            }

            if (! Hash::check($code, $row->code_hash)) {
                $row->attempt_count++;
                if ($row->attempt_count >= (int) config('frabrilike.otp.max_attempts')) {
                    $row->invalidated_at = now();
                }
                $row->save();

                return null;
            }

            $row->consumed_at = now();
            $row->save();

            return $row;
        });
    }
}
