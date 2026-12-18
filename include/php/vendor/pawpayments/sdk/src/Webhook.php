<?php

namespace PawPayments\Sdk;

use PawPayments\Sdk\Exception\WebhookVerificationException;

class Webhook
{
    /**
     * Statuses of an invoice paid in full: `success` (what arrived is within
     * the underpay tolerance the merchant configured) and `paid_over` (more
     * arrived). Only a webhook in one of them settles an order or invoice, and
     * only once coversAmount() has checked that it is for the amount being
     * settled. "Paid" here means settled in full: the gateway's own reports
     * also count `partially_paid` as paid (credited to the merchant), which
     * settles nothing on this side; see keptPartialAmount() for the partial
     * payment an expired invoice leaves.
     */
    public const PAID_STATUSES = ['success', 'paid_over'];

    /** The request header that carries a webhook's signature (see verifyRawBody()). */
    public const SIGNATURE_HEADER = 'X-Paw-Signature';

    // An amount's decimal form: sign, integer digits, fraction digits, exponent.
    // Text may not carry an exponent; the printed form of a tiny or huge float does.
    private const DECIMAL = '/\A([+-]?)([0-9]*)(?:\.([0-9]*))?(?:[eE]([+-]?[0-9]+))?\z/';
    private const ASCII_WHITESPACE = " \t\n\r\x0B\x0C";
    private const MAX_INTEGER_DIGITS = 15;

    public static function verifyRawBody(
        string $rawBody,
        string $headerSignature,
        string $apiKey
    ): bool {
        // An empty key makes the HMAC computable by anyone, and anything but the
        // 64 hex chars of a SHA-256 digest cannot be a signature.
        if ($apiKey === '' || !self::hasSignatureFormat($headerSignature)) {
            return false;
        }
        $expected = hash_hmac('sha256', $rawBody, $apiKey);
        return hash_equals($expected, strtolower($headerSignature));
    }

    /**
     * Whether $headerSignature has the form of a webhook signature: the 64 hex
     * characters (either case) of an HMAC-SHA256 digest, nothing around them.
     * verifyRawBody() refuses anything else; an integration that must look a
     * key up before it can verify can refuse such a request first.
     */
    public static function hasSignatureFormat(string $headerSignature): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/i', $headerSignature) === 1;
    }

    public static function verify(
        string $rawBody,
        string $headerSignature,
        array $payload,
        string $apiKey
    ): bool {
        return self::verifyRawBody($rawBody, $headerSignature, $apiKey);
    }

    /**
     * The payload of a webhook request whose SIGNATURE_HEADER is
     * $headerSignature (requestSignature() reads it), once it is signed with
     * $apiKey and is a JSON object.
     *
     * Anything else throws a WebhookVerificationException carrying the HTTP
     * status to answer with: 503 'Gateway not configured' while $apiKey is
     * empty (an empty HMAC key makes any signature computable; 503 so the
     * gateway retries once the key is set), 400 'Empty body', 401 'Invalid
     * signature', 400 'Invalid JSON' for a signed body that is not a JSON
     * object.
     *
     * @throws WebhookVerificationException
     */
    public static function verifyRequest(string $rawBody, string $headerSignature, string $apiKey): array
    {
        if ($apiKey === '') {
            throw new WebhookVerificationException('Gateway not configured', 503);
        }
        if ($rawBody === '') {
            throw new WebhookVerificationException('Empty body', 400);
        }
        if (!self::verifyRawBody($rawBody, $headerSignature, $apiKey)) {
            throw new WebhookVerificationException('Invalid signature', 401);
        }
        try {
            return self::parsePayload($rawBody);
        } catch (\InvalidArgumentException $e) {
            throw new WebhookVerificationException('Invalid JSON', 400, $e);
        }
    }

    /**
     * verifyRequest() for an integration that settles its own orders or
     * invoices: the payload, or null for a deposit to a permanent address
     * (isPermanentAddressDeposit()), which no order or invoice is for, so it
     * is answered 200 with nothing done. Refusals throw as in verifyRequest().
     *
     * @throws WebhookVerificationException
     */
    public static function verifyInvoiceRequest(string $rawBody, string $headerSignature, string $apiKey): ?array
    {
        $payload = self::verifyRequest($rawBody, $headerSignature, $apiKey);
        return self::isPermanentAddressDeposit($payload) ? null : $payload;
    }

    /**
     * Whether a webhook payload is for a deposit to a permanent address (it
     * names a `permanent_address_id`), not for an invoice.
     */
    public static function isPermanentAddressDeposit(array $payload): bool
    {
        return !empty($payload['permanent_address_id']);
    }

    /**
     * Whether a paid (`success` / `paid_over`) webhook pays an amount the
     * integration is about to settle, e.g. an order or invoice total.
     *
     * The gateway has already judged the payment against its own invoice: it
     * sends `success` only when what arrived is within that invoice's underpay
     * tolerance — whichever one the merchant configured, which the webhook does
     * not carry — and `paid_over` when more arrived. What is left for the
     * receiver is to check that the invoice is for this amount: it was issued
     * (`initial_fiat_amount`) for at least $total, in $currency, give or take a
     * cent of rounding. So a genuine webhook for a cheaper invoice — one made
     * with a stolen API key and an `extra` naming this order, say — never
     * settles it, whatever the tolerance.
     *
     * Every paid webhook the gateway sends carries `initial_fiat_amount`; a
     * payload without it is refused. Amounts are JSON numbers or plain decimal
     * text ('100.00'), compared in whole cents rounded half up (1.005 is 101
     * cents); hex, exponents, negative amounts and anything else are refused,
     * exactly as in the Node and Python SDKs.
     *
     * @param mixed $total
     */
    public static function coversAmount(array $payload, string $currency, $total): bool
    {
        $paidCurrency = $payload['fiat_currency'] ?? null;
        if (!is_string($paidCurrency) || $paidCurrency === '' || strtoupper($paidCurrency) !== strtoupper($currency)) {
            return false;
        }

        $issued = self::cents($payload['initial_fiat_amount'] ?? null);
        $expected = self::cents($total);
        if ($issued === null || $expected === null) {
            return false;
        }

        // One cent absorbs rounding of the fiat amounts on either side.
        return $issued >= $expected - 1;
    }

    /**
     * The webhook's `fiat_amount`, in its `fiat_currency`: what arrived, worth
     * at the live rate when it was credited, net of commission. Null when it
     * is not an amount, read as coversAmount() reads amounts: '1e3', '12,50',
     * hex, negative amounts and anything else but a plain decimal are refused,
     * never taken for 1000 or 12. Never `amount`, which is the crypto amount.
     */
    public static function fiatAmount(array $payload): ?float
    {
        return self::amount($payload['fiat_amount'] ?? null);
    }

    /**
     * What a paid webhook (PAID_STATUSES, checked with coversAmount()) settles,
     * in its `fiat_currency`: the larger of `initial_fiat_amount`, what the
     * invoice was issued for, and `fiat_amount`, what arrived, worth at the
     * live rate when it was credited, net of commission. A `success` that
     * arrived a little short, or short within the merchant's tolerance,
     * settles the issued amount (booking only what arrived would leave the
     * order or invoice unpaid over cents); a `paid_over` settles what arrived.
     * Either field counts as 0 when it is not an amount (see coversAmount()).
     */
    public static function settledAmount(array $payload): float
    {
        $settled = 0.0;
        foreach (['fiat_amount', 'initial_fiat_amount'] as $field) {
            $settled = max($settled, self::amount($payload[$field] ?? null) ?? 0.0);
        }
        return $settled;
    }

    /**
     * The SIGNATURE_HEADER of a request, as PHP's server API files it among
     * $server (default $_SERVER): HTTP_X_PAW_SIGNATURE. '' when it is absent,
     * which verifyRequest() refuses like any wrong signature.
     */
    public static function requestSignature(?array $server = null): string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', self::SIGNATURE_HEADER));
        $value = ($server ?? $_SERVER)[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    /**
     * What a `cancelled` webhook leaves with the merchant, in its
     * `fiat_currency`: its `fiat_amount` when above zero, else null (also for
     * every other status). The gateway cancels a STATIC invoice that expires
     * after a partial payment, and the merchant keeps that payment (it was
     * credited when it arrived): an integration books it as a partial payment
     * or flags it for the merchant to settle by hand. A `cancelled` webhook
     * without one paid nothing. The amount is read as coversAmount() reads
     * amounts.
     */
    public static function keptPartialAmount(array $payload): ?float
    {
        if (($payload['status'] ?? null) !== 'cancelled') {
            return null;
        }
        $kept = self::amount($payload['fiat_amount'] ?? null);
        return $kept !== null && $kept > 0 ? $kept : null;
    }

    /** The payload of a webhook body: a JSON object, else InvalidArgumentException. */
    public static function parsePayload(string $rawBody): array
    {
        $data = json_decode($rawBody, true);
        // json_decode() makes a PHP array of a JSON array too; only an object is a payload.
        if (!is_array($data) || substr(ltrim($rawBody, " \t\n\r"), 0, 1) !== '{') {
            throw new \InvalidArgumentException('Invalid webhook payload: not valid JSON');
        }
        return $data;
    }

    /**
     * $amount as a float, or null when it is not an amount (see decimal()).
     *
     * @param mixed $amount
     */
    private static function amount($amount): ?float
    {
        $decimal = self::decimal($amount);
        return $decimal === null ? null : (float) (($decimal[0] ?: '0') . '.' . ($decimal[1] ?: '0'));
    }

    /**
     * $amount in whole cents, rounded half up, or null when it is not an
     * amount (see decimal()).
     *
     * @param mixed $amount
     */
    private static function cents($amount): ?int
    {
        $decimal = self::decimal($amount);
        if ($decimal === null) {
            return null;
        }
        // Thousandths, truncated, then half up to cents.
        $milli = (int) ($decimal[0] . substr($decimal[1] . '000', 0, 3));
        return intdiv($milli, 10) + ($milli % 10 >= 5 ? 1 : 0);
    }

    /**
     * An amount as [$integer, $fraction] strings of decimal digits ($integer
     * without leading zeros, '' for none), or null when it is not one. The
     * rule of every SDK, pinned by ci/webhook-vectors.json in the SDK
     * monorepo: a JSON number is read in its shortest round-trip decimal form
     * (as JSON, JavaScript and Python print it: 1.005 is 1.005, not the binary
     * 1.00499999999999989...); text must hold a plain decimal ('12', '12.50',
     * '.5', '+3'; ASCII whitespace around it ignored), so hex, exponents,
     * separators, other digits, INF/NAN and empty text are refused; so are
     * negative amounts, and amounts of 10^15 or more, which also keeps whole
     * cents within a 64-bit integer.
     *
     * @param mixed $amount
     * @return array{0: string, 1: string}|null
     */
    private static function decimal($amount): ?array
    {
        if (is_int($amount)) {
            $text = (string) $amount;
        } elseif (is_float($amount)) {
            $text = self::shortestDecimal($amount);
        } elseif (is_string($amount)) {
            $text = trim($amount, self::ASCII_WHITESPACE);
        } else {
            return null;
        }
        if ($text === null || !preg_match(self::DECIMAL, $text, $match)) {
            return null;
        }
        $sign = $match[1];
        $integer = $match[2];
        $fraction = $match[3] ?? '';
        $exponent = $match[4] ?? '';
        if (($integer === '' && $fraction === '') || ($exponent !== '' && is_string($amount))) {
            return null;
        }

        // The significant digits and how many of them are left of the point.
        $all = $integer . $fraction;
        $digits = ltrim($all, '0');
        $point = strlen($integer) + (int) $exponent - (strlen($all) - strlen($digits));
        if ($digits === '') {
            return ['', '']; // zero, whatever its sign
        }
        if ($sign === '-' || $point > self::MAX_INTEGER_DIGITS) {
            return null;
        }
        if ($point <= 0) {
            return ['', str_repeat('0', -$point) . $digits];
        }
        return [str_pad(substr($digits, 0, $point), $point, '0'), (string) substr($digits, $point)];
    }

    /**
     * $amount with the fewest significant digits that read back as the same
     * float, the digits JSON, JavaScript and Python print for it (written as
     * e.g. '1.005' or '1.0e-5'), or null for INF and NAN: the closest decimal
     * of 15 digits, else of 16, else of 17, which always reads back.
     */
    private static function shortestDecimal(float $amount): ?string
    {
        if (!is_finite($amount)) {
            return null;
        }
        foreach ([15, 16, 17] as $precision) {
            // %g writes the locale's decimal point.
            $text = strtr(sprintf('%.' . $precision . 'g', $amount), ',', '.');
            if ((float) $text === $amount) {
                return $text;
            }
        }
        return null;
    }
}
