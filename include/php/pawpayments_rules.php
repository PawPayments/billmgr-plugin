<?php
/**
 * The money rules of the BillManager module, free of side effects.
 *
 * pawpayments_util.php opens the module log and installs error handlers the
 * moment it is included, and talks to BillManager through mgrctl. Nothing here
 * does either: these functions take the facts and return what to do, so the
 * CGI scripts stay thin and the rules are testable without a BillManager
 * install (see billmgr/tests). Expects __MODULE__ to be defined, as every
 * module script does.
 *
 * A decision is ['respond' => [code, text], 'logs' => [[level, message], ...]]
 * plus, when money moves, 'setpaid' (payment.setpaid params).
 */

// The bundled PawPayments PHP SDK, for every module script.
require_once __DIR__ . '/vendor/pawpayments/sdk/src/autoload.php';

// BillManager payment statuses that still await payment: 1 = new, 2 = payment in
// progress, 8 = initiated (where BillManager 6 leaves a payment the client has
// started until the module calls payment.setinpay).
const PAWPAYMENTS_PAYABLE_STATUSES = ['1', '2', '8'];
const PAWPAYMENTS_CREDITED_STATUS = '4';

/**
 * Whether $elid names a payment the canonical way: digits, no leading zero.
 * "0123" would be another lock (and log line) for the payment 123 is.
 */
function PawPaymentsIsElid(string $elid): bool
{
    return preg_match('/\A[1-9][0-9]{0,18}\z/', $elid) === 1;
}

/** A decision that moves no money. */
function PawPaymentsDecision(int $code, string $text, array $logs = []): array
{
    return ['respond' => [$code, $text], 'logs' => $logs];
}

/** Whether a request can be a PawPayments webhook at all, before any mgrctl call. */
function PawPaymentsLooksLikeWebhook(string $rawBody, string $signature): bool
{
    return $rawBody !== '' && \PawPayments\Sdk\Webhook::hasSignatureFormat($signature);
}

/**
 * The BillManager payment a checkout webhook is about: ['elid' => ...], or
 * ['permanent_address' => true] for a permanent-address deposit (see
 * PawPaymentsPermanentAddressAction), or a decision to answer with. Reads the
 * still unverified body, only to find the payment whose own method holds the
 * key to verify it with.
 */
function PawPaymentsResultTarget(string $rawBody): array
{
    $unverified = json_decode($rawBody, true);
    if (!is_array($unverified)) {
        return PawPaymentsDecision(400, 'Invalid JSON');
    }
    if (\PawPayments\Sdk\Webhook::isPermanentAddressDeposit($unverified)) {
        return ['permanent_address' => true];
    }
    $elid = (string) ($unverified['extra'] ?? '');
    if (!PawPaymentsIsElid($elid)) {
        return PawPaymentsDecision(400, 'Missing payment id');
    }
    return ['elid' => $elid];
}

/**
 * What the checkout rules need from a payment.info reply, or null when it
 * names no payment. `module` and `secret_key` belong to the method the payment
 * was created with — pawpaymentspayment.php signs the invoice with that key,
 * so with several PawPayments methods each payment is verified with its own.
 *
 * @param SimpleXMLElement|null|false $info
 */
function PawPaymentsPaymentFacts($info): ?array
{
    $payment = $info ? $info->payment[0] : null;
    if (!$payment || !(string) $payment->id) {
        return null;
    }
    $paymethod = $payment->paymethod[1];

    return [
        'id' => (string) $payment->id,
        'subaccount' => (string) $payment->subaccount,
        'module' => (string) ($paymethod->module ?? ''),
        'secret_key' => (string) ($paymethod->SECRET_KEY ?? ''),
        'status' => (string) $payment->status,
        'externalid' => (string) $payment->externalid,
        'currency' => (string) ($payment->currency[1]->iso ?? ''),
        'amount' => (string) $payment->paymethodamount,
        'result_host' => trim((string) ($paymethod->RESULT_HOST ?? '')),
        'manager_url' => trim((string) ($payment->manager_url ?? '')),
    ];
}

/**
 * Why payment $elid may not get a PawPayments invoice (pawpaymentspayment.php),
 * or null; whose payment it is, PawPaymentsOwnerRefusal() decides. Only a
 * payment of ours that still awaits payment: never one already credited,
 * which payment.setinpay must not put back in progress (a second paid invoice
 * would then credit it again).
 *
 * @param array|null $payment PawPaymentsPaymentFacts() of that payment
 */
function PawPaymentsCheckoutRefusal(?array $payment, string $elid = ''): ?string
{
    if ($payment === null || ($elid !== '' && $payment['id'] !== $elid)) {
        return 'payment not found';
    }
    if ($payment['module'] !== __MODULE__) {
        return 'not a ' . __MODULE__ . ' payment';
    }
    if ($payment['secret_key'] === '') {
        return 'the payment method has no API key';
    }
    if (!in_array($payment['status'], PAWPAYMENTS_PAYABLE_STATUSES, true)) {
        return "status {$payment['status']} no longer awaits payment";
    }
    return null;
}

/**
 * The BillManager session of the browser that opened the checkout: the
 * billmgrses5 cookie (the part before a ':'), else the `auth` parameter, as
 * BillManager's own payment CGIs read it; '' when neither is a session id.
 * The cookie comes first: it is what the browser signed in with, while the
 * parameter is whatever the link that opened the page says.
 */
function PawPaymentsSessionId(string $cookieHeader, string $authParam): string
{
    $session = '';
    foreach (explode(';', $cookieHeader) as $cookie) {
        $parts = explode('=', trim($cookie), 2);
        if (count($parts) === 2 && $parts[0] === 'billmgrses5') {
            $session = explode(':', $parts[1])[0];
            break;
        }
    }
    if ($session === '') {
        $session = $authParam;
    }
    // mgrctl answers whoami for a session it does not know as root (see
    // PawPaymentsSessionAccount); a value that cannot be a session id never
    // reaches it.
    return preg_match('/\A[0-9A-Za-z]{8,128}\z/', $session) === 1 ? $session : '';
}

/**
 * The client account whoami names when run with the caller's session
 * (mgrctl whoami auth=...), or null. mgrctl answers an unknown or expired
 * session as root, with no account, so only a client user (level 16) with
 * an account counts.
 *
 * @param SimpleXMLElement|null|false $whoami
 */
function PawPaymentsSessionAccount($whoami): ?string
{
    $user = $whoami ? $whoami->user[0] : null;
    if (!$user || (string) $user['level'] !== '16') {
        return null;
    }
    $account = (string) $user['account'];
    return preg_match('/\A[1-9][0-9]*\z/', $account) === 1 ? $account : null;
}

/**
 * The ids in a `subaccount elid=<account>` list: the balances (one per
 * project) of that client account.
 *
 * @param SimpleXMLElement|null|false $list
 * @return string[]
 */
function PawPaymentsSubaccountIds($list): array
{
    $ids = [];
    foreach (($list ? $list->xpath('/doc/elem/id') : false) ?: [] as $id) {
        $ids[] = (string) $id;
    }
    return $ids;
}

/**
 * Why the signed-in client may not pay payment $payment, or null: only a
 * payment on one of the client's own balances, as BillManager's own payment
 * CGIs require (the payment's subaccount belongs to the session's account).
 *
 * @param array $payment PawPaymentsPaymentFacts() of that payment
 * @param string[] $subaccounts PawPaymentsSubaccountIds() of the session's account
 */
function PawPaymentsOwnerRefusal(array $payment, array $subaccounts): ?string
{
    if ($payment['subaccount'] === '' || !in_array($payment['subaccount'], $subaccounts, true)) {
        return "payment of another client (subaccount {$payment['subaccount']})";
    }
    return null;
}

/**
 * Why the caller of the checkout may not pay payment $elid, or null: the
 * whole access decision, from what mgrctl answered. $whoami is whoami run
 * with the caller's session (null when there was none), $subaccountList the
 * `subaccount elid=<account>` list of the account whoami named. Only a client
 * session, only a list of that very account, only a payment on one of its
 * balances.
 *
 * @param array|null $payment PawPaymentsPaymentFacts() of payment $elid
 * @param SimpleXMLElement|null|false $whoami
 * @param SimpleXMLElement|null|false $subaccountList
 */
function PawPaymentsCheckoutAccessRefusal(?array $payment, string $elid, $whoami, $subaccountList): ?string
{
    $account = PawPaymentsSessionAccount($whoami);
    if ($account === null) {
        return 'no client session';
    }
    if ($payment === null || $payment['id'] !== $elid) {
        return 'payment not found';
    }
    if (!$subaccountList || (string) ($subaccountList->tparams->elid ?? '') !== $account) {
        return "no balance list of account {$account}";
    }
    return PawPaymentsOwnerRefusal($payment, PawPaymentsSubaccountIds($subaccountList));
}

/**
 * Where PawPayments posts a checkout's webhooks: ['url' => ..., 'source' => ...]
 * from the first of the method's RESULT_HOST, the host of BillManager's own
 * address (payment.info manager_url) when it is a public DNS name (the
 * documented default https://localhost:1500/billmgr, an IP or a bare internal
 * name is not where the gateway can reach /mancgi/), the host the client
 * reached BillManager at (the Host header, which the caller controls). Each
 * may be a bare host[:port] or a URL and must be a plain host name; null when
 * the chosen one is not.
 */
function PawPaymentsResultUrl(string $configuredHost, string $managerUrl, string $requestHost): ?array
{
    $candidates = ['callback host' => $configuredHost, 'manager_url' => $managerUrl, 'Host header' => $requestHost];
    foreach ($candidates as $source => $candidate) {
        if ($candidate === '') {
            continue;
        }
        if (strpos($candidate, '://') !== false) {
            $parts = parse_url($candidate);
            $candidate = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }
        $plain = preg_match('/\A[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?(?::[0-9]{1,5})?\z/i', $candidate) === 1;
        if ($source === 'manager_url' && !($plain && PawPaymentsIsPublicName($candidate))) {
            continue;
        }
        if (!$plain) {
            return null;
        }
        return ['url' => 'https://' . strtolower($candidate) . '/mancgi/pawpaymentsresult.php', 'source' => $source];
    }
    return null;
}

/** A dotted DNS name (with an optional port) that is neither localhost nor an IP literal. */
function PawPaymentsIsPublicName(string $hostPort): bool
{
    $host = strtolower(preg_replace('/:[0-9]+\z/', '', $hostPort));
    return strpos($host, '.') !== false && !preg_match('/\A[0-9.]+\z/', $host)
        && $host !== 'localhost' && substr($host, -10) !== '.localhost' && substr($host, -6) !== '.local';
}

/**
 * What the checkout webhook for payment $elid does.
 *
 * @param array|null $payment PawPaymentsPaymentFacts() of that payment
 */
function PawPaymentsResultAction(string $elid, string $rawBody, string $signature, ?array $payment): array
{
    if ($payment === null || $payment['id'] !== $elid) {
        return PawPaymentsDecision(404, 'Payment not found', [['error', "Payment not found for elid={$elid}"]]);
    }
    // A payment of another module has no key of ours to verify with.
    if ($payment['module'] !== __MODULE__) {
        return PawPaymentsDecision(401, 'Invalid signature', [['error', "Payment {$elid} is not a " . __MODULE__ . " payment"]]);
    }
    // An empty HMAC key makes any signature computable; 503 so the gateway
    // retries once the method is configured.
    if ($payment['secret_key'] === '') {
        return PawPaymentsDecision(503, 'Gateway not configured', [['error', 'PawPayments payment method has no API key configured']]);
    }
    $verified = PawPaymentsVerifiedWebhook($rawBody, $signature, $payment['secret_key'], "result callback for payment {$elid}");
    if (isset($verified['respond'])) {
        return $verified;
    }

    $payload = $verified['payload'];
    $orderId = (string) ($payload['order_id'] ?? '');
    $status = (string) ($payload['status'] ?? '');
    if ($orderId === '') {
        return PawPaymentsDecision(400, 'Missing order_id', [['error', 'Missing order_id in result callback']]);
    }

    $logs = [['debug', "Result callback: elid={$elid} order_id={$orderId} status={$status}"]];

    if (in_array($status, \PawPayments\Sdk\Webhook::PAID_STATUSES, true)) {
        if ($payment['status'] === PAWPAYMENTS_CREDITED_STATUS && $payment['externalid'] === $orderId) {
            $logs[] = ['debug', "Payment {$elid} is already credited for order_id={$orderId}, skipping"];
            return PawPaymentsDecision(200, 'Already processed', $logs);
        }
        // Money arrived for a payment that can no longer be paid: credited
        // through another invoice (the client opened the payment page twice
        // and paid both), cancelled, refunded... Only a person can sort it out.
        if (!in_array($payment['status'], PAWPAYMENTS_PAYABLE_STATUSES, true)) {
            $logs[] = ['error', "Payment {$elid} (status {$payment['status']}, externalid {$payment['externalid']}) no longer awaits payment,"
                . " but invoice {$orderId} was paid: " . ($payload['fiat_amount'] ?? '?') . ' ' . ($payload['fiat_currency'] ?? '?')
                . '; credit it manually'];
            return PawPaymentsDecision(200, 'Payment no longer awaits payment', $logs);
        }
        // The invoice was issued for paymethodamount in the payment's
        // currency (pawpaymentspayment.php); a webhook for another amount or
        // currency does not pay this payment.
        if (!\PawPayments\Sdk\Webhook::coversAmount($payload, $payment['currency'], $payment['amount'])) {
            $logs[] = ['error', "Payment {$elid}: " . ($payload['fiat_amount'] ?? '?') . ' ' . ($payload['fiat_currency'] ?? '?')
                . " received does not cover {$payment['amount']} {$payment['currency']} (order_id={$orderId}); not marking paid"];
            return PawPaymentsDecision(409, 'Amount or currency does not match the payment', $logs);
        }
        $logs[] = ['debug', "Payment {$elid} marked as paid (order_id={$orderId})"];
        return [
            'respond' => [200, 'OK'],
            'setpaid' => ['elid' => $elid, 'externalid' => $orderId, 'info' => $payload['payment_url'] ?? $orderId],
            'logs' => $logs,
        ];
    }

    switch ($status) {
        case 'partially_paid':
            $logs[] = ['debug', "Payment {$elid} partially paid, no action"];
            break;

        case 'cancelled':
            // An expired invoice the client paid in part: the merchant keeps the
            // partial, but a BillManager payment can only be paid in full.
            if (\PawPayments\Sdk\Webhook::keptPartialAmount($payload) !== null) {
                $logs[] = ['error', "Payment {$elid}: invoice {$orderId} expired after a partial payment of "
                    . $payload['fiat_amount'] . ' ' . ($payload['fiat_currency'] ?? '') . '; credit it manually'];
                break;
            }
            $logs[] = ['debug', "Payment {$elid} cancelled"];
            break;

        case 'failed':
            $logs[] = ['debug', "Payment {$elid} failed"];
            break;

        default:
            $logs[] = ['debug', "Payment {$elid} unknown status: {$status}"];
            break;
    }

    return PawPaymentsDecision(200, 'OK', $logs);
}

/**
 * Webhook::verifyRequest() with a method's non-empty $key, as a decision:
 * ['payload' => ...] for a webhook signed with it, else the refusal to answer
 * (400 for an empty body or one that is not a JSON object, 401 for a missing
 * or wrong signature), logged for $callback.
 */
function PawPaymentsVerifiedWebhook(string $rawBody, string $signature, string $key, string $callback): array
{
    try {
        return ['payload' => \PawPayments\Sdk\Webhook::verifyRequest($rawBody, $signature, $key)];
    } catch (\PawPayments\Sdk\Exception\WebhookVerificationException $e) {
        return PawPaymentsDecision($e->getHttpStatus(), $e->getMessage(), [['error', "Refused {$callback}: {$e->getMessage()}"]]);
    }
}

/**
 * A webhook no payment names the method of, verified with the key of
 * whichever of $methods signed it, which is the method it belongs to:
 * ['payload' => ..., 'method' => ...], or the decision to answer with (503
 * when no method has a key, 401 when no method's key verifies it, see
 * PawPaymentsVerifiedWebhook()).
 *
 * @param array $methods PawPaymentsMethods(): [['id', 'secret_key'], ...]
 */
function PawPaymentsVerifiedByAnyMethod(string $rawBody, string $signature, array $methods, string $callback): array
{
    $anyKey = false;
    foreach ($methods as $method) {
        // An empty key would "verify" a signature anyone can compute.
        if ($method['secret_key'] === '') {
            continue;
        }
        $anyKey = true;
        if (\PawPayments\Sdk\Webhook::verifyRawBody($rawBody, $signature, $method['secret_key'])) {
            $verified = PawPaymentsVerifiedWebhook($rawBody, $signature, $method['secret_key'], $callback);
            return isset($verified['respond']) ? $verified : $verified + ['method' => $method];
        }
    }
    if (!$anyKey) {
        return PawPaymentsDecision(503, 'Gateway not configured', [['error', 'PawPayments payment method has no API key configured']]);
    }
    return PawPaymentsDecision(401, 'Invalid signature', [['error', "Refused {$callback}: no method's key verifies its X-Paw-Signature"]]);
}

/**
 * What the checkout webhook does with a permanent-address deposit: it is not
 * bound to a BillManager payment, so it is acknowledged without any action,
 * once the key of one of $methods verifies it (no payment names the key).
 *
 * @param array $methods PawPaymentsMethods(): [['id', 'secret_key'], ...]
 */
function PawPaymentsPermanentAddressAction(string $rawBody, string $signature, array $methods): array
{
    $verified = PawPaymentsVerifiedByAnyMethod($rawBody, $signature, $methods, 'result callback (permanent address)');
    return isset($verified['respond']) ? $verified : PawPaymentsDecision(200, 'OK');
}

/**
 * What the legacy top-up webhook does (invoices issued by the top-up page
 * removed in 2.1.1). It never credits on its own. On BillManager 6 that page
 * could not issue an invoice at all (whoami carries the ids as attributes, the
 * page read an element), payment.add with an account and a bare amount creates
 * no payment there, and a payment list has no externalid to tell a repeated
 * delivery apart, so an automatic credit could go nowhere or twice. A paid
 * invoice is verified and logged as an error for the admin to credit by hand.
 * The invoice was signed with the key of whichever PawPayments method the page
 * used, so the method whose key verifies it is the one it belongs to.
 *
 * @param array $methods PawPaymentsMethods(): [['id', 'secret_key'], ...]
 */
function PawPaymentsTopupAction(string $rawBody, string $signature, array $methods): array
{
    $verified = PawPaymentsVerifiedByAnyMethod($rawBody, $signature, $methods, 'topup result callback');
    if (isset($verified['respond'])) {
        return $verified;
    }
    $payload = $verified['payload'];
    $method = $verified['method'];
    if (\PawPayments\Sdk\Webhook::isPermanentAddressDeposit($payload)) {
        // Not bound to a BillManager payment; acknowledged without any action.
        return PawPaymentsDecision(200, 'OK');
    }

    $status = (string) ($payload['status'] ?? '');
    if (!in_array($status, \PawPayments\Sdk\Webhook::PAID_STATUSES, true)) {
        return PawPaymentsDecision(200, 'OK', [['debug', "Topup result: status={$status}, no action"]]);
    }

    // Only `fiat_amount` is a fiat value; `amount` is the crypto amount.
    $orderId = (string) ($payload['order_id'] ?? '');
    $fiat = ($payload['fiat_amount'] ?? '?') . ' ' . strtoupper((string) ($payload['fiat_currency'] ?? ''));
    $client = (string) ($payload['extra'] ?? '');
    return PawPaymentsDecision(200, 'OK', [['error', "Legacy top-up invoice {$orderId} was paid: {$fiat} for client {$client}"
        . " (PawPayments method {$method['id']}); top-ups are not credited automatically any more, credit it manually"]]);
}
