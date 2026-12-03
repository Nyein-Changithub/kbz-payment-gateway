<?php
$autoload = getenv('KBZPG_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Run composer install first.\n");
    exit(1);
}
require $autoload;
spl_autoload_register(function ($class) {
    $prefix = 'Nca\\KbzPaymentGateway\\';
    if (str_starts_with($class, $prefix))
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
});
use Nca\KbzPaymentGateway\{Configuration, Gateway, GatewayException, WebhookVerifier};
use GuzzleHttp\{Client, HandlerStack, Middleware};
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

$count = 0;
$history = [];
function check(bool $condition, string $name): void
{
    global $count;
    if (!$condition)
        throw new RuntimeException('FAILED: ' . $name);
    $count++;
}
function rejects(callable $call, string $name): void
{
    try {
        $call();
    } catch (GatewayException | InvalidArgumentException $e) {
        check(true, $name);
        return;
    }
    throw new RuntimeException('FAILED (accepted): ' . $name);
}
function options(array $changes = []): Configuration
{
    return new Configuration(array_replace([
        'KBZPG_ENABLED' => 'true',
        'KBZPG_CLIENT_ID' => 'TEST-MERCHANT',
        'KBZPG_API_KEY' => 'test-key',
        'KBZPG_WEBHOOK_SECRET' => 'test-secret',
        'KBZPG_MMQR_ENABLED' => 'true',
    ], $changes));
}
function gateway(array $responses, array &$history, ?Configuration $config = null): Gateway
{
    $history = [];
    $handler = HandlerStack::create(new MockHandler($responses));
    $handler->push(Middleware::history($history));
    return new Gateway($config ?? options(), new Client(['handler' => $handler]));
}
function reply(array $body): Response
{
    return new Response(200, [], json_encode($body));
}

check(options()->checkoutOption() === '2', 'MMQR default');
check((new Configuration([]))->enabled(), 'same default for PHP and Laravel');
check(options(['KBZPG_KBZPAY_ENABLED' => true, 'KBZPG_MPU_ENABLED' => true])->checkoutOption() === '1,2,4', 'channel order');
check(!options(['KBZPG_ENABLED' => 'false'])->enabled(), 'string false');
rejects(fn() => options(['KBZPG_ENABLED' => 'maybe'])->enabled(), 'invalid boolean');
rejects(fn() => options(['KBZPG_MMQR_ENABLED' => false])->checkoutOption(), 'no channels');
rejects(fn() => options(['KBZPG_TOKEN_URL' => Configuration::PRODUCTION . '/api/auth/request-token']), 'mixed environment');
foreach (['https://evil.example', Configuration::UAT . '/api/auth/request-token"', Configuration::UAT . '/api/auth/request-token?x=1', 'https://user@paymentaggregatoruat.kbzbank.com/api/auth/request-token'] as $url) {
    rejects(fn() => options(['KBZPG_TOKEN_URL' => $url]), 'malformed endpoint');
}
$checkout = ['status' => 'Success', 'pgTxnId' => 'xx-test', 'checkoutUrl' => Configuration::UAT . '/checkout?token=xx-test'];
foreach ([['accessToken' => 'flat-token', 'expiresIn' => 60], ['isSuccess' => true, 'isError' => false, 'data' => ['accessToken' => 'nested-token', 'expiresIn' => 30]]] as $token) {
    $client = gateway([reply($token), reply(['data' => $checkout])], $history);
    $session = $client->initiate('ORDER-1', '1500.50', 'MMQR test');
    check($session === $checkout, 'checkout response');
    $request = $history[1]['request'];
    $body = json_decode((string) $request->getBody(), true);
    check($body['CheckoutPaymentOption'] === '2' && $body['amount'] === 1500.5 && $body['serviceCharges'] === 0, 'payment fields');
    check($request->getHeaderLine('Authorization') === 'Bearer ' . ($token['accessToken'] ?? $token['data']['accessToken']), 'bearer token');
    check(json_decode((string) $history[0]['request']->getBody(), true) === ['ClientId' => 'TEST-MERCHANT', 'ApiKey' => 'test-key'], 'token fields exact case');
    check($history[1]['options']['allow_redirects'] === false, 'no HTTP redirects');
}
$client = gateway([reply(['accessToken' => 't']), reply($checkout)], $history);
$client->initiate('SHOP-ORDER-1', '25000.00', 'Order payment', '100.00', 'customer@example.com');
$payload = json_decode((string) $history[1]['request']->getBody(), true);
check($payload['serviceCharges'] === 100 && $payload['email'] === 'customer@example.com', 'project-independent initiation arguments');
check(!array_key_exists('scope', $payload) && !array_key_exists('booking_type', $payload), 'only bank fields are sent');
$client = gateway([], $history);
rejects(fn() => $client->initiate('ORDER-OLD', '1', '', 'remote'), 'old booking scope cannot become a service charge');
check(count($history) === 0, 'old scope rejected before network');
foreach (['0', '-1', '1.001', '1e3', 'NaN', '10000000000', ' 10', '01'] as $amount) {
    $client = gateway([], $history);
    rejects(fn() => $client->initiate('ORDER', $amount), 'bad amount');
    check(count($history) === 0, 'reject before network');
}
$client = gateway([], $history, options(['KBZPG_ENABLED' => 'false']));
rejects(fn() => $client->initiate('ORDER', '10.00'), 'disabled checkout');
$client = gateway([reply(['accessToken' => 'query-token']), reply(['data' => ['code' => '00', 'status' => 'Pending']])], $history, options(['KBZPG_ENABLED' => false]));
check($client->query('xx-existing')['status'] === 'Pending', 'query works while checkout disabled');
check(json_decode((string) $history[1]['request']->getBody(), true) === ['PgTxnId' => 'xx-existing'], 'query case');
foreach (['https://evil.example/pay', 'http://paymentaggregatoruat.kbzbank.com/pay', 'https://user@paymentaggregatoruat.kbzbank.com/pay'] as $url) {
    $client = gateway([reply(['accessToken' => 'x']), reply(array_replace($checkout, ['checkoutUrl' => $url]))], $history);
    rejects(fn() => $client->initiate('ORDER', '1'), 'unsafe redirect');
}
$client = gateway([new Response(401, [], 'private-bank-response')], $history);
try {
    $client->requestToken();
    throw new LogicException('Should fail');
} catch (GatewayException $e) {
    check(!str_contains((string) $e, 'private-bank-response') && $e->getPrevious() === null, 'sanitized HTTP failure');
}
foreach ([new Response(200, [], 'invalid'), reply(['isSuccess' => false, 'data' => ['accessToken' => 'wrong']]), reply(['accessToken' => '']), reply(['code' => '05', 'data' => ['accessToken' => 'wrong']])] as $response) {
    $client = gateway([$response], $history);
    rejects(fn() => $client->requestToken(), 'bad token response');
}
$client = gateway([reply(['accessToken' => 'x']), new GuzzleHttp\Exception\ConnectException('secret key', new GuzzleHttp\Psr7\Request('POST', Configuration::UAT))], $history);
rejects(fn() => $client->initiate('ORDER', '1'), 'initiation transport failure');
check(count($history) === 2, 'no automatic initiation retry');
check(Gateway::successful(['code' => '00', 'status' => 'Success']), 'query paid');
check(!Gateway::successful(['code' => '00', 'status' => 'Pending']), 'pending is unpaid');
check(!Gateway::successful(['code' => 0, 'status' => 'Success']), 'strict success code');
check(!Gateway::terminal(['code' => '99', 'status' => 'Success']), 'provider error remains unconfirmed');
check(Gateway::terminal(['code' => '05', 'status' => 'Closed']), 'closed terminal');

$verifier = new WebhookVerifier(options());
$time = '2026-12-01T05:00:00Z';
$now = strtotime($time);
$data = ['MerchantOrderId' => 'ORDER-1', 'Code' => '00', 'Status' => 'Success', 'PgTxnId' => 'kp-final', 'PgMerchantId' => 'TEST-MERCHANT'];
$raw = json_encode($data);
$sign = fn($body, $stamp = null) => hash_hmac('sha256', ($stamp ?? $time) . '.' . $body, 'test-secret');
check(WebhookVerifier::successful($verifier->verify($raw, $time, $sign($raw), $now)), 'verified paid webhook');
rejects(fn() => $verifier->verify($raw . ' ', $time, $sign($raw), $now), 'exact raw body');
rejects(fn() => $verifier->verify($raw, $time, $sign($raw), $now + 301), 'stale timestamp');
rejects(fn() => $verifier->verify($raw, $time, $sign($raw), $now - 301), 'future timestamp');
rejects(fn() => $verifier->verify($raw, $time, '', $now), 'unsigned');
rejects(fn() => (new WebhookVerifier(options(['KBZPG_WEBHOOK_SECRET' => 'wrong'])))->verify($raw, $time, $sign($raw), $now), 'wrong secret');
$other = json_encode(array_replace($data, ['PgMerchantId' => 'OTHER']));
rejects(fn() => $verifier->verify($other, $time, $sign($other), $now), 'wrong merchant');
$missing = json_encode(array_diff_key($data, ['PgTxnId' => true]));
rejects(fn() => $verifier->verify($missing, $time, $sign($missing), $now), 'missing transaction ID');
$badTime = '2026-02-31T05:00:00Z';
rejects(fn() => $verifier->verify($raw, $badTime, $sign($raw, $badTime), strtotime('2026-03-03T05:00:00Z')), 'invalid calendar date');
$fractional = '2026-12-01T05:00:00.1234567Z';
check(WebhookVerifier::successful($verifier->verify($raw, $fractional, $sign($raw, $fractional), $now)), 'ISO timestamp with .NET fractional precision');
check(!WebhookVerifier::successful(['Code' => '99', 'Status' => 'Success']), 'webhook provider error is unpaid');

check(options()->httpOptions()['timeout'] === 20.0, 'default total timeout');
check(options()->httpOptions()['connect_timeout'] === 10.0, 'default connect timeout');
foreach ([['KBZPG_TIMEOUT' => '0'], ['KBZPG_TIMEOUT' => 'not-a-number'], ['KBZPG_TIMEOUT' => '1', 'KBZPG_CONNECT_TIMEOUT' => '2']] as $changes) {
    rejects(fn() => options($changes), 'invalid HTTP deadlines');
}
$client = gateway([reply(['accessToken' => 'custom']), reply($checkout)], $history, options(['KBZPG_TIMEOUT' => '8.5', 'KBZPG_CONNECT_TIMEOUT' => '3']));
$client->initiate('ORDER-TIMEOUTS', '1');
check($history[1]['options']['timeout'] === 8.5 && $history[1]['options']['connect_timeout'] === 3.0, 'configured timeouts reach transport');
check($history[1]['options']['verify'] === true, 'TLS verification enforced');
foreach (['https://paymentaggregatoruat.kbzbank.com/checkout?token=x y', 'https://paymentaggregatoruat.kbzbank.com/\\evil.example', "https://paymentaggregatoruat.kbzbank.com/checkout\n"] as $url) {
    check(!options()->validCheckoutUrl($url), 'malformed checkout URL rejected');
}
foreach (['[]', '{"data":[]}', '{"data":null}', 'null'] as $rawResponse) {
    $client = gateway([new Response(200, [], $rawResponse)], $history);
    rejects(fn() => $client->requestToken(), 'response must be a JSON object with object data');
}
$client = gateway([reply(['accessToken' => 't']), new Response(503, [], 'secret-bank-response')], $history);
try {
    $client->initiate('ORDER-UNCERTAIN', '1');
    throw new LogicException('Should fail');
} catch (GatewayException $e) {
    check($e->operation() === 'initiate' && $e->httpStatus() === 503 && $e->paymentStateUncertain(), 'safe initiation failure metadata');
    check($e->getPrevious() === null && !str_contains((string) $e, 'secret-bank-response'), 'metadata does not expose bank response');
}
$client = gateway([new Response(401)], $history);
try {
    $client->requestToken();
    throw new LogicException('Should fail');
} catch (GatewayException $e) {
    check($e->operation() === 'token' && !$e->paymentStateUncertain(), 'token failure did not attempt initiation');
}
$client = gateway([reply(['accessToken' => 't']), reply(['code' => '99', 'status' => 'Pending'])], $history);
check(!Gateway::successful($client->query('xx-existing')), 'provider errors do not authorize payment');
$client = gateway([reply(['accessToken' => 't']), reply(['data' => ['code' => '00', 'status' => 'Pending', 'extra' => ['nested' => 'value']]])], $history);
check($client->query('xx-existing')['extra'] === ['nested' => 'value'], 'nested response properties remain arrays');

foreach (['0', '1', '2', '3', '4', '5', '1,2,4'] as $option) {
    $client = gateway([reply(['accessToken' => 't']), reply($checkout)], $history);
    $client->initiate('CHANNEL-ORDER', '100.00', '', '0.00', null, $option);
    $sent = json_decode((string) $history[1]['request']->getBody(), true);
    check($sent['CheckoutPaymentOption'] === $option, 'per-request channel ' . $option);
}
check(Configuration::normalizeCheckoutOption('4, 1,4,2') === '1,2,4', 'canonical channel list');
check(options(['KBZPG_CHECKOUT_OPTION' => '0'])->checkoutOption() === '0', 'full gateway configured option');
foreach (['', '0,1', '6', '1,,2', 'KBZPay'] as $option) {
    $client = gateway([], $history);
    rejects(fn() => $client->initiate('INVALID-CHANNEL', '100', '', '0.00', null, $option), 'invalid per-request channel');
    check(count($history) === 0, 'channel validation before token request');
}
$client = gateway([reply(['accessToken' => 't']), reply($checkout)], $history, options(['KBZPG_CHECKOUT_OPTION' => '4']));
$client->initiate('OVERRIDE', '100', '', '0.00', null, '1');
check(json_decode((string) $history[1]['request']->getBody(), true)['CheckoutPaymentOption'] === '1', 'per-call option precedes configuration');
foreach (['05', '99', 0] as $code) {
    $client = gateway([reply(['accessToken' => 't']), reply(['code' => $code, 'data' => ['code' => '00', 'status' => 'Success']])], $history);
    rejects(fn() => $client->query('xx-existing'), 'outer error cannot become inner success');
}
foreach ([['data' => ['code' => '00', 'status' => 'Success']], ['code' => '00', 'data' => ['code' => '99', 'status' => 'Success']]] as $body) {
    $client = gateway([reply(['accessToken' => 't']), reply($body)], $history);
    check(Gateway::successful($client->query('xx-existing')) === (($body['data']['code']) === '00'), 'nested query success gate');
}
$decoder = new class implements \Nca\KbzPaymentGateway\ResponseDecoderInterface {
    public function decode(string $body, string $operation, int $httpStatus): array
    {
        $parsed = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (isset($parsed['result']) && is_array($parsed['result'])) {
            $body = json_encode($parsed['result'], JSON_THROW_ON_ERROR);
        }
        return (new \Nca\KbzPaymentGateway\ResponseDecoder())->decode($body, $operation, $httpStatus);
    }
};
$adapterHistory = [];
$handler = HandlerStack::create(new MockHandler([
    reply(['result' => ['accessToken' => 'adapted']]),
    reply(['result' => $checkout]),
    reply(['result' => ['accessToken' => 'adapted']]),
    reply(['result' => array_replace($checkout, ['checkoutUrl' => 'https://evil.example'])]),
]));
$handler->push(Middleware::history($adapterHistory));
$client = new Gateway(options(), new Client(['handler' => $handler]), $decoder);
check($client->initiate('ADAPTED', '100') === $checkout, 'replaceable decoder handles changed bank envelope');
rejects(fn() => $client->initiate('ADAPTED-INVALID', '100'), 'custom decoder cannot bypass checkout URL validation');
$client = gateway([reply(['accessToken' => 'production']), reply(array_replace($checkout, ['checkoutUrl' => Configuration::PRODUCTION . '/checkout?token=x']))], $history, options(['KBZPG_BASE_URL' => Configuration::PRODUCTION]));
$client->initiate('PRODUCTION-MOCK', '100');
check((string) $history[0]['request']->getUri() === Configuration::PRODUCTION . '/api/auth/request-token', 'production token URL');
check((string) $history[1]['request']->getUri() === Configuration::PRODUCTION . '/api/pg/InitiatePaymentTransaction', 'production initiation URL');
if (class_exists(\Illuminate\Foundation\Application::class)) {
    $app = new \Illuminate\Foundation\Application(sys_get_temp_dir());
    $app->instance('config', new \Illuminate\Config\Repository());
    $provider = new \Nca\KbzPaymentGateway\Laravel\KbzPaymentGatewayServiceProvider($app);
    $injectedHttp = new Client(['handler' => HandlerStack::create(new MockHandler([reply(['accessToken' => 'injected'])]))]);
    $app->instance('kbzpg.http_client', $injectedHttp);
    $app->instance(\Nca\KbzPaymentGateway\ResponseDecoderInterface::class, $decoder);
    $provider->register();
    $provider->boot();
    check($app->make(\Nca\KbzPaymentGateway\ResponseDecoderInterface::class) === $decoder, 'Laravel preserves custom decoder binding');
    check($app->make(Configuration::class)->checkoutOption() === '2', 'Laravel config defaults');
    check($app->make(Gateway::class) instanceof Gateway, 'Laravel gateway resolution');
    check($app->make(WebhookVerifier::class) instanceof WebhookVerifier, 'Laravel verifier resolution');
    $app['config']->set('kbzpg_sdk.KBZPG_CLIENT_ID', 'TEST-MERCHANT');
    $app['config']->set('kbzpg_sdk.KBZPG_API_KEY', 'test-key');
    $app->forgetInstance(Configuration::class);
    $app->forgetInstance(Gateway::class);
    check($app->make(Gateway::class)->requestToken() === 'injected', 'Laravel uses replaceable HTTP binding');
    check($app['config']->get('kbzpg') === null, 'existing config namespace untouched');
    check(count(\Illuminate\Support\ServiceProvider::pathsToPublish(get_class($provider), 'kbzpg-config')) === 1, 'Laravel config publish');

}
echo "PASS: $count assertions; all HTTP mocked; no bank requests.\n";
