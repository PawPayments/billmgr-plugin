#!/usr/bin/php
<?php

set_include_path(get_include_path() . PATH_SEPARATOR . "/usr/local/mgr5/include/php");
define('__MODULE__', "pmpawpayments");
require_once 'pawpayments_util.php';
require_once __DIR__ . '/../include/php/vendor/pawpayments/sdk/src/Exception/PawPaymentsApiException.php';
require_once __DIR__ . '/../include/php/vendor/pawpayments/sdk/src/Version.php';
require_once __DIR__ . '/../include/php/vendor/pawpayments/sdk/src/PawPaymentsClient.php';

echo "Content-Type: text/html; charset=utf-8\n\n";

$param = CgiInput();

$elid = (string) ($param['elid'] ?? '');
if (!PawPaymentsIsElid($elid)) {
    die("This payment cannot be paid.");
}

// Only the signed-in client the payment belongs to, as BillManager's own
// payment CGIs require: the session's account (whoami) must own the payment's
// balance (subaccount). Decided before the payment's lock (a payment stays on
// its balance), so no one else can hold it up.
$whoami = $param['auth'] !== '' ? LocalQuery("whoami", [], $param['auth']) : null;
$account = PawPaymentsSessionAccount($whoami);
if ($account === null) {
    Debug("Payment {$elid}: no client session, no invoice created");
    die("Please sign in to BillManager and pay from your account.");
}
$balances = LocalQuery("subaccount", ["elid" => $account]);
// The decisions live in pawpayments_rules.php: only the client's own payment of
// ours that still awaits payment gets an invoice, its webhooks posted to a host
// name. The reason for a refusal goes to the log only.
$refusal = PawPaymentsCheckoutAccessRefusal(PawPaymentsPaymentFacts(LocalQuery("payment.info", ["elid" => $elid])), $elid, $whoami, $balances);

if ($refusal === null) {
    // One checkout or webhook per payment at a time (see PawPaymentsLockPayment).
    if (!PawPaymentsLockPayment($elid)) {
        die("Busy, please try again.");
    }
    // Read again under the lock: the status a webhook may have just changed.
    $info = LocalQuery("payment.info", ["elid" => $elid]);
    $facts = PawPaymentsPaymentFacts($info);
    $refusal = PawPaymentsCheckoutRefusal($facts, $elid) ?? PawPaymentsOwnerRefusal($facts, PawPaymentsSubaccountIds($balances));
}
if ($refusal !== null) {
    Error("Payment {$elid}: {$refusal}; no invoice created");
    die("This payment cannot be paid.");
}
$result = PawPaymentsResultUrl($facts['result_host'], $facts['manager_url'], (string) ($_SERVER['HTTP_HOST'] ?? ''));
if ($result === null) {
    Error("Payment {$elid}: no host name for the webhook URL (set the method's callback host)");
    die("Payment creation failed: no callback host");
}
$resultUrl = $result['url'];
Debug("Payment {$elid}: webhooks to {$resultUrl} (from the {$result['source']})");
$payment = $info->payment[0];

$amount = (float) $payment->paymethodamount;
$currency = (string) ($payment->currency[1]->iso ?? 'USD');

$secretKey = $facts['secret_key'];
$baseUrl = (string) ($payment->paymethod[1]->API_BASE_URL ?? '') ?: 'https://api.pawpayments.com';
$ttlSetting = trim((string) ($payment->paymethod[1]->DEFAULT_TTL ?? ''));
$ttl = PawPaymentsInvoiceTtl($ttlSetting);
if ($ttlSetting !== '' && $ttlSetting !== (string) $ttl) {
    Debug("Payment {$elid}: Invoice TTL setting " . json_encode($ttlSetting) . " used as {$ttl} s (300 to 86400, empty or 0: 3600)");
}

$client = new \PawPayments\Sdk\PawPaymentsClient($secretKey, $baseUrl);

try {
    $data = $client->createInvoice([
        'extra' => $elid,
        'amount' => $amount,
        'fiat_currency' => $currency,
        // Fixed-price order: STATIC keeps the invoice open after an underpayment so the
        // customer can top it up; VARY (right for balance top-ups) finalises on the
        // first payment, making a shortfall terminal.
        'billing_type' => 'STATIC',
        'ttl' => $ttl,
        'metadata' => [
            'source' => 'billmanager',
            'flow' => 'checkout',
        ],
        'notify_url' => $resultUrl,
    ]);
} catch (\PawPayments\Sdk\Exception\PawPaymentsApiException $e) {
    Error("API error: " . $e->getMessage());
    die("Payment creation failed: " . htmlspecialchars($e->getMessage()));
}

$paymentUrl = $data['payment_url'] ?? '';
if (!$paymentUrl) {
    Error("No payment_url in response");
    die("No payment URL returned");
}

// BillManager 6 keeps a payment the client has started as "initiated" (8). Like
// BillManager's own modules, mark it as being paid and link it to the invoice.
LocalQuery("payment.setinpay", [
    "elid" => $elid,
    "externalid" => (string) ($data['order_id'] ?? ''),
    "info" => $paymentUrl,
]);

Debug("Redirecting payment {$elid} to {$paymentUrl}");

echo '<html>
<head><meta http-equiv="content-type" content="text/html; charset=utf-8" /></head>
<body>
<form name="payment_redirect" method="GET" action="' . htmlspecialchars($paymentUrl) . '">
</form>
<script>document.payment_redirect.submit();</script>
</body>
</html>';
