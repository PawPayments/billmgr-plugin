<?php

namespace PawPayments\Sdk;

use PawPayments\Sdk\Exception\PawPaymentsApiException;

class PawPaymentsClient
{
    /** The PawPayments API; also what an empty $baseUrl (an unset setting) means. */
    public const DEFAULT_BASE_URL = 'https://api.pawpayments.com';

    private string $apiKey;
    private string $baseUrl;
    private int $timeout;

    public function __construct(
        string $apiKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        int $timeout = 30
    ) {
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim(trim($baseUrl), '/') ?: self::DEFAULT_BASE_URL;
        $this->timeout = $timeout;
    }

    // ─── Catalog ───────────────────────────────────────────────────────────

    public function listAssets(): array
    {
        return $this->request('GET', '/api/v2/assets');
    }

    public function getRates(array $params = []): array
    {
        return $this->request('GET', '/api/v2/rates' . $this->buildQuery($params));
    }

    // ─── Merchant ──────────────────────────────────────────────────────────

    public function getBalance(): array
    {
        return $this->request('GET', '/api/v2/balance');
    }

    /**
     * Unified income/payout/refund ledger feed (paginated).
     * Optional filters: page, per_page, date_from, date_to, type (income|payout|refund).
     *
     * @return array{items: array, pagination: array}
     */
    public function listLedger(array $params = []): array
    {
        return $this->requestList('GET', '/api/v2/ledger' . $this->buildQuery($params));
    }

    // ─── Invoices ──────────────────────────────────────────────────────────

    public function createInvoice(array $params): array
    {
        return $this->request('POST', '/api/v2/invoices', $params);
    }

    public function getInvoice(string $orderId): array
    {
        return $this->request('GET', '/api/v2/invoices/' . self::segment($orderId));
    }

    /**
     * List invoices (paginated). Optional filters: page, per_page, sort, order,
     * date_from, date_to, order_ids (array or string), status, asset.
     *
     * @return array{items: array, pagination: array}
     */
    public function listInvoices(array $params = []): array
    {
        return $this->requestList('GET', '/api/v2/invoices' . $this->buildQuery($params));
    }

    /** Resend the merchant webhook for an invoice. */
    public function notifyInvoice(string $orderId): array
    {
        return $this->request('POST', '/api/v2/invoices/' . self::segment($orderId) . '/notify');
    }

    /**
     * Price an invoice without creating it: for each asset, what the customer
     * would send, the fees and what your balance would be credited. Takes
     * `amount` (required), `fiat_currency`, `assets` (array or comma-separated
     * string), `fee_bearer` and `price_modifier`, as createInvoice() does.
     */
    public function quoteInvoice(array $params): array
    {
        return $this->request('GET', '/api/v2/invoices/quote' . $this->buildQuery($params));
    }

    /**
     * Refund a `high_risk` payment: to the address it came from, or to
     * `refund_address` when $params names one (that needs a whitelisted IP,
     * as payouts do).
     */
    public function refundInvoice(string $orderId, array $params = []): array
    {
        return $this->request('POST', '/api/v2/invoices/' . self::segment($orderId) . '/refund', $params);
    }

    /**
     * Sandbox key only: move a sandbox invoice into `status` (`success`,
     * `partially_paid`, `paid_over`, `expired`, `cancelled`, ...), with an
     * optional `paid_amount`, `send_webhook` and `notify_url`.
     */
    public function simulateInvoice(string $orderId, array $params): array
    {
        return $this->request('POST', '/api/v2/invoices/' . self::segment($orderId) . '/simulate', $params);
    }

    // ─── Payouts ───────────────────────────────────────────────────────────

    /**
     * Create a single payout.
     *
     * Accepts `address`, `amount`, `fiat_currency`, `asset`, optional `ref` and
     * optional `fee_bearer` (`merchant` | `client`): who pays the network fee,
     * the API's default when omitted
     * (https://docs.pawpayments.com/payouts#who-pays-fee_bearer).
     *
     * $uniqId is sent as `x-uniq-id`, the payout's idempotency key; one is
     * generated when it is omitted. The same key with the same request
     * returns the first answer again instead of paying twice, so to retry a
     * payout whose answer was lost (a timeout), pass your own key and send it
     * again with that SAME key: a new key is a new payout. The same key with
     * another request, or while the first is still running, is refused with
     * 409 `DUPLICATE`; a refused payout (400 `PAYOUT_FAILED`) frees the key.
     */
    public function createPayout(array $params, ?string $uniqId = null): array
    {
        return $this->request('POST', '/api/v2/payouts', $params, [
            'x-uniq-id: ' . ($uniqId ?? $this->uuid4()),
        ]);
    }

    /**
     * Create a batch of up to 200 payouts. Each item accepts the same fields as
     * {@see createPayout()}, including the optional `fee_bearer`. Per-item
     * failures are reported individually in the response. $uniqId works as
     * for createPayout(): sending the batch again with the same key never
     * pays an item twice.
     *
     * @param array<int, array> $items
     */
    public function createPayoutBatch(array $items, ?string $uniqId = null): array
    {
        return $this->request('POST', '/api/v2/payouts/batch', ['items' => array_values($items)], [
            'x-uniq-id: ' . ($uniqId ?? $this->uuid4()),
        ]);
    }

    public function getPayout(string $payoutId): array
    {
        return $this->request('GET', '/api/v2/payouts/' . self::segment($payoutId));
    }

    /**
     * Price a payout without creating it: the amount in the asset, the
     * network fee, what the recipient receives and what your balance is
     * debited. Takes `asset`, `amount`, `fiat_currency` (required),
     * `fee_bearer` and `address`, as createPayout() does; needs no
     * whitelisted IP.
     */
    public function quotePayout(array $params): array
    {
        return $this->request('GET', '/api/v2/payouts/quote' . $this->buildQuery($params));
    }

    /**
     * List payouts (paginated). Same filters as {@see listInvoices()}.
     *
     * @return array{items: array, pagination: array}
     */
    public function listPayouts(array $params = []): array
    {
        return $this->requestList('GET', '/api/v2/payouts' . $this->buildQuery($params));
    }

    // ─── Notifications ─────────────────────────────────────────────────────

    /**
     * List webhook delivery attempts (paginated).
     * Optional filters: page, per_page, invoice_id.
     *
     * @return array{items: array, pagination: array}
     */
    public function listNotifications(array $params = []): array
    {
        return $this->requestList('GET', '/api/v2/notifications' . $this->buildQuery($params));
    }

    /** Send a test webhook to `$url`, or to the merchant's callback URL when omitted. */
    public function testNotification(?string $url = null): array
    {
        return $this->request('POST', '/api/v2/notifications/test', $url !== null ? ['url' => $url] : null);
    }

    // ─── Permanent addresses ───────────────────────────────────────────────

    /**
     * Get-or-create a permanent deposit address.
     * Pass either 'family' or 'asset' (or both).
     */
    public function createPermanentAddress(array $params): array
    {
        return $this->request('POST', '/api/v2/permanent', $params);
    }

    public function getPermanentAddress(string $addressId): array
    {
        return $this->request('GET', '/api/v2/permanent/' . self::segment($addressId));
    }

    public function listPermanentAddresses(array $params = []): array
    {
        return $this->request('GET', '/api/v2/permanent' . $this->buildQuery($params));
    }

    public function deactivatePermanentAddress(string $addressId): array
    {
        return $this->request('DELETE', '/api/v2/permanent/' . self::segment($addressId));
    }

    // ─── Internals ─────────────────────────────────────────────────────────

    /**
     * $id as one path segment, so `/`, `..` or `?` stay inside it, encoded as
     * a path is (rawurlencode: a space is %20, where urlencode's + would be a
     * literal plus). Dots are not encoded, and cURL resolves a `.` or `..`
     * segment to another path, so an id made only of those, or an empty one,
     * is refused before any request.
     */
    private static function segment(string $id): string
    {
        if ($id === '' || $id === '.' || $id === '..') {
            throw new \InvalidArgumentException('PawPayments: invalid id ' . json_encode($id));
        }

        return rawurlencode($id);
    }

    /**
     * Build a query string, joining array values with commas (e.g. `order_ids`,
     * `assets`) and serialising booleans as `true`/`false`. Returns '' when empty.
     */
    private function buildQuery(array $params): string
    {
        $normalized = [];
        foreach ($params as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (is_array($value)) {
                $value = implode(',', $value);
            } elseif (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $normalized[$key] = $value;
        }

        return empty($normalized) ? '' : '?' . http_build_query($normalized);
    }

    /** Generate an RFC 4122 version 4 UUID. */
    private function uuid4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Perform a request and unwrap the payload (`result` / `data` / raw body).
     *
     * @param array<string>|null $extraHeaders Pre-formatted header lines (e.g. "x-uniq-id: …").
     */
    private function request(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
    {
        $decoded = $this->send($method, $path, $body, $extraHeaders);

        return $decoded['result'] ?? $decoded['data'] ?? $decoded;
    }

    /**
     * Perform a request to a paginated endpoint and normalise the envelope to
     * `['items' => [...], 'pagination' => [...]]`.
     *
     * @return array{items: array, pagination: array}
     */
    private function requestList(string $method, string $path): array
    {
        $decoded = $this->send($method, $path);
        $items = $decoded['result'] ?? $decoded['data'] ?? [];

        return [
            'items' => $items,
            'pagination' => $decoded['pagination'] ?? [
                'page' => 1,
                'per_page' => count($items),
                'total' => count($items),
                'pages' => 1,
            ],
        ];
    }

    /**
     * Execute the HTTP call and return the decoded JSON body, throwing
     * {@see PawPaymentsApiException} on transport or API errors.
     *
     * @param array<string> $extraHeaders
     */
    private function send(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
    {
        $url = $this->baseUrl . $path;
        $ch = curl_init();

        $headers = array_merge([
            'x-api-key: ' . $this->apiKey,
            'Accept: application/json',
            'User-Agent: ' . Version::USER_AGENT,
        ], $extraHeaders);

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            // Never follow a redirect: it would carry the x-api-key header to
            // whatever host the Location names. A redirect is an error instead.
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        if ($method === 'POST') {
            // Every body is a JSON object: an empty array would encode as `[]`.
            $json = json_encode($body ?: new \stdClass());
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Content-Length: ' . strlen($json);
        } elseif ($method === 'DELETE') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new PawPaymentsApiException(
                'cURL error: ' . $curlError,
                'CURL_ERROR',
                null
            );
        }

        if ($httpCode >= 300 && $httpCode < 400) {
            throw new PawPaymentsApiException(
                "Unexpected redirect (HTTP {$httpCode})",
                'UNEXPECTED_REDIRECT',
                $httpCode
            );
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            throw new PawPaymentsApiException(
                'Invalid JSON response',
                'INVALID_RESPONSE',
                $httpCode
            );
        }

        if ($httpCode >= 400 || (isset($decoded['ok']) && $decoded['ok'] === false)) {
            $err = $decoded['error'] ?? null;
            if (is_array($err)) {
                $errorCode = (string) ($err['code'] ?? 'UNKNOWN');
                $errorMsg = (string) ($err['message'] ?? 'API error');
            } else {
                $errorCode = (string) ($decoded['code'] ?? $err ?? 'UNKNOWN');
                $errorMsg = (string) ($decoded['message'] ?? $err ?? 'API error');
            }
            throw new PawPaymentsApiException($errorMsg, $errorCode, $httpCode);
        }

        return $decoded;
    }
}
