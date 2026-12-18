<?php

namespace PawPayments\Sdk;

/**
 * What the API accepts when an invoice is created (POST /api/v2/invoices),
 * for integrations that check a value before they send it: the fiat
 * currencies an invoice can be priced in and the bounds of its `ttl`.
 *
 * The values are the API's; the SDK monorepo's CI (ci/sdk-contract.py) holds
 * them equal to the published API spec and to the Node SDK's and the Blesta
 * gateway's lists.
 */
final class Invoice
{
    /** The `fiat_currency` values an invoice can be created in (ISO 4217, upper case). */
    public const SUPPORTED_FIATS = [
        'USD', 'EUR', 'GBP', 'CAD', 'AUD', 'CHF', 'JPY', 'NZD', 'SGD', 'HKD',
        'NGN', 'KRW', 'ILS', 'RON', 'ARS', 'INR', 'IDR', 'MXN', 'MYR', 'TRY',
        'PLN', 'BRL', 'THB',
    ];

    /** The shortest `ttl`, in seconds, an invoice can be created with. */
    public const TTL_MIN = 300;
    /** The longest `ttl`, in seconds. */
    public const TTL_MAX = 86400;
    /** The `ttl` of an invoice created without one, in seconds. */
    public const TTL_DEFAULT = 3600;

    private function __construct()
    {
    }

    /** Whether an invoice can be priced in $code (any case). */
    public static function supportsFiat(string $code): bool
    {
        return in_array(strtoupper($code), self::SUPPORTED_FIATS, true);
    }

    /**
     * The `ttl` to create an invoice with for a lifetime setting, such as a
     * plugin's "Invoice TTL (seconds)": TTL_DEFAULT when it is empty, 0 or not
     * a whole number of seconds, else the setting within TTL_MIN..TTL_MAX, so
     * an out-of-range setting never makes every invoice fail.
     *
     * @param mixed $setting
     */
    public static function ttl($setting): int
    {
        $setting = is_int($setting) ? (string) $setting : trim(is_string($setting) ? $setting : '');
        if (preg_match('/\A[0-9]{1,9}\z/', $setting) !== 1 || (int) $setting === 0) {
            return self::TTL_DEFAULT;
        }
        return max(self::TTL_MIN, min(self::TTL_MAX, (int) $setting));
    }
}
