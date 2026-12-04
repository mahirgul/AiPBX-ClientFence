<?php

declare(strict_types=1);

// Run with php -n so the local cURL exchange can be substituted without a network.
if (extension_loaded('curl')) {
    fwrite(STDERR, "Run this test with php -n.\n");
    exit(1);
}

$curlOptions = [
    'CURLOPT_CUSTOMREQUEST', 'CURLOPT_HTTPHEADER', 'CURLOPT_PROXY',
    'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_SSL_VERIFYHOST', 'CURLOPT_WRITEFUNCTION',
    'CURLOPT_FOLLOWLOCATION', 'CURLOPT_PROTOCOLS_STR', 'CURLOPT_CONNECTTIMEOUT',
    'CURLOPT_TIMEOUT', 'CURLINFO_RESPONSE_CODE',
];
foreach ($curlOptions as $index => $option) {
    define($option, $index + 1);
}
final class TestExchange
{
    public static array $request;
    public static array $options = [];
    public static int $status = 200;
    public static array $data = ['state' => 'active', 'enabled' => true];
    public static ?string $rawBody = null;
    public static bool $transportFail = false;
}

if (!extension_loaded('curl')) {
    function curl_init(string $url): object
    {
        return (object) ['url' => $url];
    }
    function curl_setopt_array(object $handle, array $options): void
    {
        TestExchange::$options = $options;
        TestExchange::$request = [$options[constant('CURLOPT_CUSTOMREQUEST')], $handle->url];
    }
    function curl_exec(object $handle): bool
    {
        if (TestExchange::$transportFail) {
            return false;
        }
        $payload = TestExchange::$rawBody ?? json_encode(['success' => TestExchange::$status >= 200 && TestExchange::$status < 300, 'data' => TestExchange::$data], JSON_THROW_ON_ERROR);
        $writer = TestExchange::$options[constant('CURLOPT_WRITEFUNCTION')] ?? null;
        if (is_callable($writer)) {
            $written = $writer($handle, $payload);
            return $written === strlen($payload);
        }
        return true;
    }
    function curl_getinfo(): int
    {
        return TestExchange::$status;
    }
    function curl_error(): string
    {
        return TestExchange::$transportFail ? 'simulated timeout' : '';
    }
}

function verify(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

require_once dirname(__DIR__) . '/library/Plugin/AiPbxSip/AiPbxSip.php';
$config = tempnam(sys_get_temp_dir(), 'clientfence-adapter-');
file_put_contents($config, '<?php return ["url"=>"https://pbx.example.test","token"=>"apbx_' . str_repeat('x', 30) . '"];');
putenv('CLIENTFENCE_AIPBX_CONFIG=' . $config);
try {
    $adapter = new AiPbxSip();
    $order = ['id' => 42];
    $url = 'https://pbx.example.test/api/v1/clientfence/42';
    verify($adapter->activate([], $order)['enabled'] === true && TestExchange::$request === ['PUT', $url], 'Activation');
    verify(TestExchange::$options[constant('CURLOPT_PROXY')] === '', 'Proxy disabled');
    verify(TestExchange::$options[constant('CURLOPT_SSL_VERIFYPEER')] === true, 'SSL verify peer');
    verify(TestExchange::$options[constant('CURLOPT_SSL_VERIFYHOST')] === 2, 'SSL verify host');
    verify(TestExchange::$options[constant('CURLOPT_FOLLOWLOCATION')] === false, 'Redirects disabled');
    verify(TestExchange::$options[constant('CURLOPT_PROTOCOLS_STR')] === 'https', 'HTTPS protocol pinned');
    verify($adapter->renew([], $order)['state'] === 'active' && TestExchange::$request === ['GET', $url], 'Renewal');

    TestExchange::$data = ['state' => 'suspended', 'enabled' => false];
    foreach (['activate', 'renew', 'unsuspend'] as $method) {
        try {
            $adapter->$method([], $order);
            throw new LogicException("$method accepted a disabled service");
        } catch (RuntimeException $error) {
            verify(str_contains($error->getMessage(), 'not active'), "$method returned the wrong error");
        }
    }

    TestExchange::$data = ['state' => 'cancelled', 'enabled' => false];
    verify($adapter->delete([], $order)['state'] === 'cancelled' && TestExchange::$request === ['DELETE', $url], 'Permanent deletion');
    TestExchange::$status = 409;
    try {
        $adapter->delete([], $order);
        throw new LogicException('Deletion accepted a conflicting order state');
    } catch (RuntimeException $error) {
        verify(str_contains($error->getMessage(), 'refused'), 'Deletion conflict returned the wrong error');
    }

    TestExchange::$rawBody = json_encode(['success' => false, 'error' => ['code' => 'CLIENTFENCE_ORDER', 'message' => 'Wait for the old SIP registrations to expire, then retry deletion.']], JSON_THROW_ON_ERROR);
    try {
        $adapter->delete([], $order);
        throw new LogicException('Deletion accepted active SIP registration conflict');
    } catch (RuntimeException $error) {
        verify(str_contains($error->getMessage(), 'registrations to expire'), 'Registration expiry conflict returned wrong error');
    }

    TestExchange::$status = 503;
    TestExchange::$rawBody = json_encode(['success' => false, 'error' => [
        'code' => 'CLIENTFENCE_LIVE_SIP_UNCONFIRMED',
        'details' => ['state' => 'suspended', 'enabled' => false, 'live_sip_deactivation' => 'unconfirmed'],
    ]], JSON_THROW_ON_ERROR);
    try {
        $adapter->suspend([], $order);
        throw new LogicException('Unconfirmed live SIP deactivation was reported as success');
    } catch (RuntimeException $error) {
        verify(str_contains($error->getMessage(), 'disabled in the PBX database'), 'The message omitted the committed order change');
        verify(str_contains($error->getMessage(), 'live SIP deactivation could not be confirmed'), 'The message omitted the live SIP result');
    }

    TestExchange::$status = 429;
    TestExchange::$rawBody = json_encode(['success' => false, 'error' => ['message' => 'Too fast']], JSON_THROW_ON_ERROR);
    try {
        $adapter->status([], $order);
        throw new LogicException('429 did not throw');
    } catch (RuntimeException $error) {
        verify(str_contains($error->getMessage(), 'rate-limited'), '429 returned wrong error');
    }

    TestExchange::$status = 200;
    TestExchange::$rawBody = str_repeat('x', 1048577);
    try {
        $adapter->status([], $order);
        throw new LogicException('Oversized response accepted');
    } catch (RuntimeException $error) {
        verify(str_contains($error->getMessage(), 'Could not reach'), 'Oversized body returned wrong error');
    }

    TestExchange::$rawBody = null;
    TestExchange::$transportFail = true;
    try {
        $adapter->status([], $order);
        throw new LogicException('Transport failure ignored');
    } catch (RuntimeException $error) {
        verify(str_contains($error->getMessage(), 'Could not reach'), 'Transport error returned wrong message');
    } finally {
        TestExchange::$transportFail = false;
    }
} finally {
    unlink($config);
}
echo "ClientFence adapter lifecycle checks passed.\n";
