<?php

namespace App\Support;

/**
 * Numéros de téléphone : normalisation au format E.164 (+22670123456) et masquage dans les messages.
 * Pays et préfixes autorisés : config/phone.php.
 */
final class PhoneNumber
{
    public const INVALID = 'invalid';
    public const COUNTRY_NOT_ALLOWED = 'country_not_allowed';

    /** « +22670123456 », ou null si le numéro est invalide ou hors des pays autorisés */
    public static function normalize(?string $input): ?string
    {
        return self::parse($input)['phone'];
    }

    /**
     * Accepte « 70 12 34 56 », « 70123456 », « +22670123456 », « 0022670123456 » (espaces, points, tirets…).
     *
     * @return array{phone: ?string, error: ?string}
     */
    public static function parse(?string $input): array
    {
        $raw = trim((string) $input);

        if ($raw === '' || !preg_match('/^\+?[\d\s.\-\/()]+$/', $raw)) {
            return self::fail(self::INVALID);
        }

        $digits = preg_replace('/\D/', '', $raw);
        $international = str_starts_with($raw, '+');
        $default = self::countries()[config('phone.default_country')];

        // « 00226… » : indicatif international (un numéro local n'est jamais aussi long)
        if (!$international && str_starts_with($digits, '00') && strlen($digits) > $default['length']) {
            $international = true;
            $digits = substr($digits, 2);
        }

        if (!$international) {
            if (strlen($digits) === $default['length']) {
                return self::check($default, $digits);
            }
            if (str_starts_with($digits, $default['dial_code']) && strlen($digits) === strlen($default['dial_code']) + $default['length']) {
                return self::check($default, substr($digits, strlen($default['dial_code'])));
            }

            return self::fail(self::INVALID);
        }

        foreach (self::countries() as $country) {
            if (str_starts_with($digits, $country['dial_code'])) {
                $national = substr($digits, strlen($country['dial_code']));

                return strlen($national) === $country['length'] ? self::check($country, $national) : self::fail(self::INVALID);
            }
        }

        return self::fail(self::COUNTRY_NOT_ALLOWED);
    }

    /** « +226 70 •• •• 56 » : indicatif, deux premiers et deux derniers chiffres */
    public static function mask(string $phone): string
    {
        foreach (self::countries() as $country) {
            if (str_starts_with($phone, '+' . $country['dial_code'])) {
                $pairs = str_split(substr($phone, strlen($country['dial_code']) + 1), 2);
                $last = count($pairs) - 1;

                return '+' . $country['dial_code'] . ' ' . implode(' ', array_map(
                    fn ($pair, $i) => $i === 0 || $i === $last ? $pair : str_repeat('•', strlen($pair)),
                    $pairs,
                    array_keys($pairs)
                ));
            }
        }

        return substr($phone, 0, 4) . ' •• ' . substr($phone, -2);
    }

    /** « Burkina Faso » ou « Burkina Faso, Mali » */
    public static function allowedCountryNames(): string
    {
        return implode(', ', array_column(self::countries(), 'name'));
    }

    private static function check(array $country, string $national): array
    {
        foreach ($country['prefixes'] as $prefix) {
            if (str_starts_with($national, (string) $prefix)) {
                return ['phone' => '+' . $country['dial_code'] . $national, 'error' => null];
            }
        }

        return self::fail(self::INVALID);
    }

    private static function fail(string $error): array
    {
        return ['phone' => null, 'error' => $error];
    }

    private static function countries(): array
    {
        return config('phone.countries');
    }
}
