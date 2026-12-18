<?php

require_once __DIR__ . '/pawpayments_rules.php';

date_default_timezone_set("UTC");
$log_file = fopen("/usr/local/mgr5/var/" . __MODULE__ . ".log", "a");
$default_xml_string = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<doc/>\n";

function Debug($str) {
    global $log_file;
    fwrite($log_file, date("M j H:i:s") . " [" . getmypid() . "] " . __MODULE__ . " DEBUG " . $str . "\n");
}

function Error($str) {
    global $log_file;
    fwrite($log_file, date("M j H:i:s") . " [" . getmypid() . "] " . __MODULE__ . " ERROR " . $str . "\n");
}

function tmErrorHandler($errno, $errstr, $errfile, $errline) {
    Error($errno . ": " . $errstr . ". In file: " . $errfile . ". On line: " . $errline);
    return true;
}
set_error_handler("tmErrorHandler");

function tmExceptionHandler($exception) {
    Error($exception->getMessage());
    return true;
}
set_exception_handler("tmExceptionHandler");

function LocalQuery($function, $param, $auth = null) {
    $cmd = "/usr/local/mgr5/sbin/mgrctl -m billmgr -o xml " . escapeshellarg($function) . " ";
    foreach ($param as $key => $value) {
        $cmd .= escapeshellarg($key) . "=" . escapeshellarg($value) . " ";
    }
    if ($auth !== null) {
        $cmd .= " auth=" . escapeshellarg($auth);
    }
    $out = [];
    exec($cmd, $out);
    $out_str = implode("\n", $out);
    return simplexml_load_string($out_str);
}

function CgiInput($skip_auth = false) {
    if (!$skip_auth) {
        $input = $_SERVER["QUERY_STRING"];
    } else {
        if ($_SERVER["REQUEST_METHOD"] === 'POST') {
            $input = file_get_contents("php://stdin", null, null, 0, $_SERVER['CONTENT_LENGTH']);
        } else {
            $input = $_SERVER["QUERY_STRING"];
        }
    }

    $param = [];
    parse_str($input, $param);
    if (!$skip_auth) {
        $param["auth"] = PawPaymentsSessionId((string) ($_SERVER["HTTP_COOKIE"] ?? ''), is_string($param["auth"] ?? null) ? $param["auth"] : '');
    }

    return $param;
}

/**
 * Settings of every PawPayments payment method (a provider may have one per
 * currency or project, each with its own key), read from their own paymethod
 * records. Only webhooks no payment names need this (legacy top-ups,
 * permanent-address deposits); checkout webhooks use the key of the payment's
 * own method (payment.info).
 */
function PawPaymentsMethods() {
    $methods = [];
    $paymethods = LocalQuery("paymethod", []);
    if (!$paymethods) {
        return $methods;
    }
    foreach ($paymethods->xpath('//elem') as $pm) {
        if ((string) ($pm->module ?? '') !== __MODULE__) {
            continue;
        }
        $detail = LocalQuery("paymethod.edit", ["elid" => (string) $pm->id]);
        $methods[] = [
            'id' => (string) $pm->id,
            'secret_key' => (string) ($detail->SECRET_KEY ?? ''),
        ];
    }
    return $methods;
}

const PAWPAYMENTS_HTTP_REASONS = [
    200 => 'OK', 400 => 'Bad Request', 401 => 'Unauthorized', 404 => 'Not Found',
    409 => 'Conflict', 503 => 'Service Unavailable',
];

/**
 * Sends the HTTP status and $text, then stops. ihttpd, which runs mancgi
 * scripts, ignores a CGI `Status:` header (the reply stays 200) but honours a
 * status line, so the gateway sees the real code: no retry after a 4xx, a retry
 * after a 503.
 */
function PawPaymentsRespond($code, $text) {
    echo "HTTP/1.1 {$code} " . (PAWPAYMENTS_HTTP_REASONS[$code] ?? '') . "\r\n";
    echo "Content-Type: text/plain; charset=utf-8\n\n";
    die($text);
}

/**
 * Raw body and X-Paw-Signature of a webhook, refusing (400) anything that
 * cannot be one before any mgrctl call: an unauthenticated request must not
 * cost BillManager a subprocess.
 */
function PawPaymentsWebhookRequest() {
    $rawBody = (string) ReadRawPostBody();
    $signature = \PawPayments\Sdk\Webhook::requestSignature();
    if (!PawPaymentsLooksLikeWebhook($rawBody, $signature)) {
        PawPaymentsRespond(400, "Not a PawPayments webhook");
    }
    return [$rawBody, $signature];
}

const PAWPAYMENTS_LOCK_DIR = '/usr/local/mgr5/var/pmpawpayments-locks';
const PAWPAYMENTS_LOCK_BUCKETS = 256;
const PAWPAYMENTS_LOCK_WAIT_SECONDS = 20;

/**
 * Takes an exclusive lock on payment $elid, held until the script ends (the
 * handle is kept in a static); false if it could not be taken in
 * PAWPAYMENTS_LOCK_WAIT_SECONDS. The checkout (status check -> invoice ->
 * payment.setinpay) and the webhook (status check -> payment.setpaid) of one
 * payment take it, so neither acts on a status the other is about to change:
 * a checkout must not put a payment the webhook has just credited back in
 * progress. The lock files live in a root-only directory (not /tmp, where
 * another local user could plant a symlink or hold the lock), one of
 * PAWPAYMENTS_LOCK_BUCKETS per elid hash (bounded, whatever elids callers
 * send; two payments sharing one only wait for each other), opened
 * close-on-exec so no child process keeps it.
 */
function PawPaymentsLockPayment(string $elid): bool {
    static $locks = [];
    if (!PawPaymentsIsElid($elid)) {
        return false;
    }
    if (!is_dir(PAWPAYMENTS_LOCK_DIR) && !@mkdir(PAWPAYMENTS_LOCK_DIR, 0700, true) && !is_dir(PAWPAYMENTS_LOCK_DIR)) {
        Error("Payment {$elid}: cannot create " . PAWPAYMENTS_LOCK_DIR);
        return false;
    }
    $path = PAWPAYMENTS_LOCK_DIR . '/payment-' . (crc32($elid) % PAWPAYMENTS_LOCK_BUCKETS) . '.lock';
    $previous = umask(0077);
    $handle = @fopen($path, 'ce');
    umask($previous);
    if ($handle === false || is_link($path)) {
        Error("Payment {$elid}: cannot open its lock file");
        return false;
    }
    $deadline = microtime(true) + PAWPAYMENTS_LOCK_WAIT_SECONDS;
    while (!flock($handle, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $deadline) {
            Error("Payment {$elid}: its lock is still held after " . PAWPAYMENTS_LOCK_WAIT_SECONDS . " s");
            return false;
        }
        usleep(100000);
    }
    $locks[$elid] = $handle;
    return true;
}

/** Writes the `logs` of a pawpayments_rules.php decision to the module log. */
function PawPaymentsLog(array $logs) {
    foreach ($logs as [$level, $message]) {
        $level === 'error' ? Error($message) : Debug($message);
    }
}

function ReadRawPostBody() {
    if ($_SERVER["REQUEST_METHOD"] !== 'POST') {
        return '';
    }
    $size = $_SERVER["CONTENT_LENGTH"] ?? $_SERVER["HTTP_CONTENT_LENGTH"] ?? 0;
    if ($size > 0 && !feof(STDIN)) {
        return fread(STDIN, $size);
    }
    return '';
}
