<?php

namespace App\Services\Meta;

/**
 * Customer identifiers as Meta wants them (08-analytics-meta 6.5, 6.6). Every personal field is a 64-character SHA-256
 * hash of the value normalized by Meta's rules; there is no plain-text property. Passwords, OTPs, tokens, bKash
 * Transaction IDs and payment proof have no property at all, so leaving them out is structural. fbp and fbc are
 * Meta's own browser cookies, forwarded as they are.
 */
final readonly class MetaUserData
{
    public function __construct(
        public ?string $em = null,
        public ?string $ph = null,
        public ?string $fn = null,
        public ?string $ln = null,
        public ?string $clientIpAddress = null,
        public ?string $clientUserAgent = null,
        public ?string $fbp = null,
        public ?string $fbc = null,
    ) {}

    /** Hashes and normalizes the raw values; the only constructor that accepts plain text. */
    public static function from(
        ?string $email = null,
        ?string $phone = null,
        ?string $firstName = null,
        ?string $lastName = null,
        ?string $ip = null,
        ?string $userAgent = null,
        ?string $fbp = null,
        ?string $fbc = null,
    ): self {
        return new self(
            em: self::hash($email === null ? '' : mb_strtolower(trim($email))),
            ph: self::hash(self::phoneDigits($phone)),
            fn: self::hash($firstName === null ? '' : mb_strtolower(trim($firstName))),
            ln: self::hash($lastName === null ? '' : mb_strtolower(trim($lastName))),
            clientIpAddress: self::blank($ip),
            clientUserAgent: self::blank($userAgent),
            fbp: self::blank($fbp),
            fbc: self::blank($fbc),
        );
    }

    /** Digits only, with the country code: Bangladesh 01XXXXXXXXX becomes 8801XXXXXXXXX. */
    private static function phoneDigits(?string $phone): string
    {
        $digits = preg_replace('/\D/', '', (string) $phone) ?? '';

        return preg_match('/^01[0-9]{9}$/', $digits) === 1 ? '88'.$digits : $digits;
    }

    private static function hash(string $normalized): ?string
    {
        return $normalized === '' ? null : hash('sha256', $normalized);
    }

    private static function blank(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : $value;
    }

    /** The Meta `user_data` object: only fields that have a value. @return array<string, string> */
    public function toArray(): array
    {
        return array_filter([
            'em' => $this->em, 'ph' => $this->ph, 'fn' => $this->fn, 'ln' => $this->ln,
            'client_ip_address' => $this->clientIpAddress, 'client_user_agent' => $this->clientUserAgent,
            'fbp' => $this->fbp, 'fbc' => $this->fbc,
        ], fn ($v) => $v !== null);
    }

    /** @param array<string, string> $data a toArray() result read back from the queue */
    public static function fromArray(array $data): self
    {
        return new self($data['em'] ?? null, $data['ph'] ?? null, $data['fn'] ?? null, $data['ln'] ?? null,
            $data['client_ip_address'] ?? null, $data['client_user_agent'] ?? null, $data['fbp'] ?? null, $data['fbc'] ?? null);
    }
}
