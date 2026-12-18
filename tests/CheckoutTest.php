<?php

use PHPUnit\Framework\TestCase;

/**
 * pawpaymentspayment.php: which payments get a PawPayments invoice, and where
 * its webhooks go. Anyone can call the script with any elid; only the
 * signed-in client whose payment it is gets an invoice.
 */
class CheckoutTest extends TestCase
{
    private function payment(array $over = []): array
    {
        return $over + [
            'id' => '123',
            'subaccount' => '1',
            'module' => 'pmpawpayments',
            'secret_key' => 'billmgr_method_key_42',
            'status' => '1',
            'externalid' => '',
            'currency' => 'USD',
            'amount' => '25.00',
            'result_host' => '',
            'manager_url' => '',
        ];
    }

    public function testAPaymentThatAwaitsPaymentGetsAnInvoice(): void
    {
        foreach (['1', '2', '8'] as $status) {
            $this->assertNull(PawPaymentsCheckoutRefusal($this->payment(['status' => $status])), $status);
        }
    }

    public function testACreditedPaymentIsNeverPutBackInProgress(): void
    {
        // payment.setinpay on a credited payment would let a second paid invoice credit it again
        $this->assertStringContainsString('no longer awaits payment',
            PawPaymentsCheckoutRefusal($this->payment(['status' => '4', 'externalid' => 'po1'])));
        foreach (['3', '5', '6', '7'] as $status) {
            $this->assertNotNull(PawPaymentsCheckoutRefusal($this->payment(['status' => $status])), $status);
        }
    }

    public function testOnlyOurOwnConfiguredPayments(): void
    {
        $this->assertSame('payment not found', PawPaymentsCheckoutRefusal(null));
        $this->assertSame('not a pmpawpayments payment', PawPaymentsCheckoutRefusal($this->payment(['module' => 'pmother'])));
        $this->assertSame('the payment method has no API key', PawPaymentsCheckoutRefusal($this->payment(['secret_key' => ''])));
    }

    public function testTheWebhookUrlIsOnAHostName(): void
    {
        $url = fn(string $host): string => "https://{$host}/mancgi/pawpaymentsresult.php";
        $chosen = fn(...$args) => PawPaymentsResultUrl(...$args);
        // the method's setting, then BillManager's own public address, then the Host header
        $this->assertSame(['url' => $url('billing.example.com'), 'source' => 'callback host'],
            $chosen('billing.example.com', 'https://my.example.org/billmgr', 'evil.example.net'));
        $this->assertSame(['url' => $url('my.example.org'), 'source' => 'manager_url'],
            $chosen('', 'https://my.example.org/billmgr', 'evil.example.net'));
        $this->assertSame(['url' => $url('my.host:1500'), 'source' => 'Host header'], $chosen('', '', 'My.Host:1500'));
        // a setting written as a URL is read for its host
        $this->assertSame($url('billing.example.com'), $chosen('https://billing.example.com/', '', '')['url']);
        $this->assertSame($url('billing.example.com:8443'), $chosen('https://billing.example.com:8443/x', '', '')['url']);
        // BillManager's own address only when the gateway can reach it by name
        foreach (['https://localhost:1500/billmgr', 'https://10.0.0.5:1500/billmgr', 'https://billing:1500/',
                  'https://x.localhost/', 'https://billing.local/', 'not a url'] as $managerUrl) {
            $this->assertSame($url('client.example.com'), $chosen('', $managerUrl, 'client.example.com')['url'], $managerUrl);
        }
        foreach (['', 'evil.example.net/x?', 'a b', 'host@evil', 'evil.example.net#', "host\r\nX: y", '-host'] as $host) {
            $this->assertNull($chosen('', '', $host), $host);
        }
        // a bad setting does not fall back to what the caller sent
        $this->assertNull($chosen('bad host', '', 'evil.example.net'));
        $this->assertNull($chosen('https://user@/', '', 'evil.example.net'));
    }

    public function testOnlyACanonicalElidOfThePaymentItself(): void
    {
        foreach (['123', '1', '9999999999999999999'] as $elid) {
            $this->assertTrue(PawPaymentsIsElid($elid), $elid);
        }
        foreach (['0123', '0', '', '12a', "123\n", '-1', '1e3', '99999999999999999999'] as $elid) {
            $this->assertFalse(PawPaymentsIsElid($elid), $elid);
        }
        $this->assertSame('payment not found', PawPaymentsCheckoutRefusal($this->payment(['id' => '124']), '123'));
        $this->assertNull(PawPaymentsCheckoutRefusal($this->payment(), '123'));
    }

    public function testTheSessionIsTheBrowsersCookieFirst(): void
    {
        $ses = '1f40b5acfc0f5a493ed94cc4';
        $this->assertSame($ses, PawPaymentsSessionId("billmgrlang5=dragon:ru; billmgrses5={$ses}", ''));
        $this->assertSame($ses, PawPaymentsSessionId("billmgrses5={$ses}:extra;other=1", ''));
        // the cookie wins over the parameter of the link that opened the page
        $this->assertSame($ses, PawPaymentsSessionId("billmgrses5={$ses}", 'aaaaaaaaaaaaaaaaaaaaaaaa'));
        $this->assertSame($ses, PawPaymentsSessionId('billmgrlang5=dragon:ru', $ses));
        $this->assertSame($ses, PawPaymentsSessionId('', $ses));
        // not a session id: never handed to mgrctl
        foreach (['', 'short', "{$ses} x", "{$ses}' elid='1", str_repeat('a', 129)] as $bad) {
            $this->assertSame('', PawPaymentsSessionId('', $bad), $bad);
            $this->assertSame('', PawPaymentsSessionId("billmgrses5={$bad}", ''), $bad);
        }
        $this->assertSame('', PawPaymentsSessionId('', "{$ses}\n"));
        $this->assertSame('', PawPaymentsSessionId('xbillmgrses5=' . $ses, ''));
        // the first billmgrses5 cookie counts; a malformed one is no session, the parameter is not tried
        $this->assertSame($ses, PawPaymentsSessionId("billmgrses5={$ses}; billmgrses5=bbbbbbbbbbbbbbbbbbbbbbbb", ''));
        $this->assertSame('', PawPaymentsSessionId('billmgrses5=deleted!', $ses));
    }

    public function testOnlyAClientSessionNamesAnAccount(): void
    {
        $whoami = fn(string $user) => simplexml_load_string("<doc>{$user}<path level=\"16\" name=\"client1\">1</path></doc>");
        $this->assertSame('4', PawPaymentsSessionAccount($whoami('<user level="16" name="client1" id="1" account="4"/>')));
        // mgrctl answers an unknown or expired session as root, without an account
        $this->assertNull(PawPaymentsSessionAccount($whoami('<user realname="root" level="30" name="root"/>')));
        $this->assertNull(PawPaymentsSessionAccount($whoami('<user level="30" name="root" account="4"/>')));
        $this->assertNull(PawPaymentsSessionAccount($whoami('<user level="28" name="admin" id="3" account="1"/>')));
        foreach (['', '1', '15', '17', '160'] as $level) {
            $this->assertNull(PawPaymentsSessionAccount($whoami("<user level=\"{$level}\" name=\"c\" account=\"4\"/>")), $level);
        }
        foreach (['', '0', '04', '4 ', 'x'] as $account) {
            $this->assertNull(PawPaymentsSessionAccount($whoami("<user level=\"16\" name=\"c\" account=\"{$account}\"/>")), $account);
        }
        $this->assertNull(PawPaymentsSessionAccount($whoami('')));
        $this->assertNull(PawPaymentsSessionAccount(false));
        $this->assertNull(PawPaymentsSessionAccount(null));
    }

    public function testOnlyThePaymentOfTheSignedInClient(): void
    {
        $list = simplexml_load_string('<doc><elem><balance>0.00 $</balance><id>1</id></elem><elem><id>7</id></elem>'
            . '<tparams><elid>4</elid></tparams></doc>');
        $this->assertSame(['1', '7'], PawPaymentsSubaccountIds($list));
        $this->assertSame([], PawPaymentsSubaccountIds(simplexml_load_string('<doc><tparams><elid>9</elid></tparams></doc>')));
        $this->assertSame([], PawPaymentsSubaccountIds(false));

        $this->assertNull(PawPaymentsOwnerRefusal($this->payment(['subaccount' => '7']), ['1', '7']));
        $this->assertSame('payment of another client (subaccount 2)',
            PawPaymentsOwnerRefusal($this->payment(['subaccount' => '2']), ['1', '7']));
        $this->assertNotNull(PawPaymentsOwnerRefusal($this->payment(['subaccount' => '']), ['1', '']));
        $this->assertNotNull(PawPaymentsOwnerRefusal($this->payment(), []));
    }

    public function testTheCheckoutIsOnlyForTheOwnerOfThePayment(): void
    {
        $client = fn(string $account) => simplexml_load_string("<doc><user level=\"16\" name=\"c\" id=\"1\" account=\"{$account}\"/></doc>");
        $root = simplexml_load_string('<doc><user realname="root" level="30" name="root"/></doc>');
        $balances = fn(string $account, string ...$ids) => simplexml_load_string('<doc>'
            . implode('', array_map(fn($id) => "<elem><id>{$id}</id></elem>", $ids)) . "<tparams><elid>{$account}</elid></tparams></doc>");
        $payment = $this->payment(['subaccount' => '1']);
        $decide = fn($whoami, $list, $p = null, $elid = '123') => PawPaymentsCheckoutAccessRefusal($p ?? $payment, $elid, $whoami, $list);

        $this->assertNull($decide($client('4'), $balances('4', '1', '7')));
        // an unknown session is answered as root: no client, whatever the payment
        $this->assertSame('no client session', $decide($root, $balances('4', '1')));
        $this->assertSame('no client session', $decide(null, $balances('4', '1')));
        $this->assertSame('no client session', $decide(false, false));
        // another client's payment
        $this->assertSame('payment of another client (subaccount 1)', $decide($client('5'), $balances('5', '2')));
        // a balance list that is not the session account's own does not count
        $this->assertSame('no balance list of account 5', $decide($client('5'), $balances('4', '1')));
        $this->assertSame('no balance list of account 4', $decide($client('4'), false));
        $this->assertNotNull($decide($client('4'), $balances('4')));
        // the payment named, and no other
        $this->assertSame('payment not found', $decide($client('4'), $balances('4', '1'), null, '124'));
        $this->assertSame('payment not found', PawPaymentsCheckoutAccessRefusal(null, '123', $client('4'), $balances('4', '1')));
    }

    public function testAnEmptyTtlSettingIsTheDefaultHour(): void
    {
        // an empty setting is an empty SimpleXML element: truthy, read as a string
        $method = simplexml_load_string('<doc><paymethod><DEFAULT_TTL/></paymethod></doc>')->paymethod[0];
        $this->assertTrue((bool) $method->DEFAULT_TTL);
        $this->assertSame(3600, \PawPayments\Sdk\Invoice::ttl((string) ($method->DEFAULT_TTL ?? '')));
        foreach (['', ' ', '1h', '-5', '12.5'] as $setting) {
            $this->assertSame(3600, \PawPayments\Sdk\Invoice::ttl($setting), $setting);
        }
        $this->assertSame(7200, \PawPayments\Sdk\Invoice::ttl(' 7200 '));
        // within the API's bounds, 5 minutes to 24 hours
        $this->assertSame(3600, \PawPayments\Sdk\Invoice::ttl('0'));
        $this->assertSame(3600, \PawPayments\Sdk\Invoice::ttl('000'));
        $this->assertSame(300, \PawPayments\Sdk\Invoice::ttl('60'));
        $this->assertSame(86400, \PawPayments\Sdk\Invoice::ttl('999999999'));
    }

    public function testFactsCarryTheCallbackHost(): void
    {
        $info = simplexml_load_string('<doc><payment><id>123</id><status>1</status><externalid/><paymethodamount>25.00'
            . '</paymethodamount><currency/><currency><iso>USD</iso></currency><paymethod/><paymethod><module>pmpawpayments'
            . '</module><SECRET_KEY>k</SECRET_KEY><RESULT_HOST> billing.example.com </RESULT_HOST></paymethod></payment></doc>');
        $this->assertSame('billing.example.com', PawPaymentsPaymentFacts($info)['result_host']);
        $this->assertSame('123', PawPaymentsPaymentFacts($info)['id']);
        $this->assertSame('', PawPaymentsPaymentFacts($info)['manager_url']);
    }
}
