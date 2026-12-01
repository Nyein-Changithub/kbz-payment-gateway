<?php
namespace Nca\KbzPaymentGateway;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

final class Gateway
{
    private ClientInterface $http;
    public function __construct(private Configuration $config, ?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client();
    }

    public function requestToken(): string
    {
        $client = $this->config->value('KBZPG_CLIENT_ID');
        $key = $this->config->value('KBZPG_API_KEY');
        if (trim($client) === '' || trim($key) === '') throw new GatewayException('KBZ credentials are missing.');
        $data = $this->post('token', ['ClientId'=>$client, 'ApiKey'=>$key]);
        $token = $data['accessToken'] ?? null;
        if (!is_string($token) || trim($token) === '' || preg_match('/[\r\n]/', $token)) {
            throw new GatewayException('KBZ returned no valid access token.');
        }
        return $token;
    }

    public function initiate(string $orderId, string $amount, string $description = '', string $serviceCharges = '0.00', ?string $email = null): array
    {
        if (!$this->config->enabled()) throw new GatewayException('Gateway is disabled.');
        if (trim($orderId) === '' || strlen($orderId) > 50) throw new \InvalidArgumentException('Order ID must contain 1–50 bytes.');
        if (preg_match('//u', $description) !== 1 || preg_match_all('/./us', $description) > 250) throw new \InvalidArgumentException('Description exceeds 250 characters or is invalid UTF-8.');
        $payload = [
            'merchantOrderId'=>$orderId, 'merchantId'=>$this->config->value('KBZPG_CLIENT_ID'),
            'amount'=>self::decimal($amount, true), 'serviceCharges'=>self::decimal($serviceCharges, false),
            'currency'=>'MMK', 'description'=>$description, 'CheckoutPaymentOption'=>$this->config->checkoutOption(),
        ];
        if ($email !== null) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Invalid email.');
            $payload['email'] = $email;
        }
        $data = $this->post('initiate', $payload, $this->requestToken());
        if (($data['status'] ?? null) !== 'Success' || !is_string($data['pgTxnId'] ?? null) ||
            trim($data['pgTxnId']) === '' || !is_string($data['checkoutUrl'] ?? null) ||
            !$this->config->validCheckoutUrl($data['checkoutUrl'])) throw new GatewayException('KBZ returned an invalid checkout session; reconcile this order before retrying.', 'initiate', null, true);
        return $data;
    }

    public function query(string $pgTxnId): array
    {
        if (trim($pgTxnId) === '') throw new \InvalidArgumentException('PgTxnId is required.');

        return $this->post('query', ['PgTxnId'=>$pgTxnId], $this->requestToken());
    }

    public static function successful(array $result): bool
    {
        return ($result['code'] ?? null) === '00' && ($result['status'] ?? null) === 'Success';
    }

    public static function terminal(array $result): bool
    {
        if (($result['code'] ?? null) === '99') return false;
        return self::successful($result) || in_array($result['status'] ?? null, ['Fail','Expired','Closed','Cancelled'], true);
    }

    private static function decimal(string $value, bool $positive): float
    {

        if (!preg_match('/^(0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D', $value) || ($positive && (float)$value <= 0)) {
            throw new \InvalidArgumentException('Amount must be a valid nonnegative decimal with at most 2 places; payment must be positive.');
        }
        return (float) $value;
    }

    private function post(string $kind, array $payload, ?string $token = null): array
    {
        $headers = ['Accept'=>'application/json', 'Content-Type'=>'application/json'];
        $options = $this->config->httpOptions();
        if ($token !== null) $headers['Authorization'] = 'Bearer '.$token;
        try {
            $response = $this->http->request('POST', $this->config->endpoint($kind), [
                'headers'=>$headers, 'json'=>$payload,
            ] + $options);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {

            throw new GatewayException('KBZ '.$kind.' transport failed; payment state is unconfirmed.', $kind, null, $kind === 'initiate');
        }
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new GatewayException('KBZ '.$kind.' returned HTTP '.$response->getStatusCode().'; payment state is unconfirmed.', $kind, $response->getStatusCode(), $kind === 'initiate');
        }
        $raw = (string) $response->getBody();
        try { $object = json_decode($raw, false, 512, JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) {
            throw new GatewayException('KBZ returned invalid JSON.', $kind, $response->getStatusCode(), $kind === 'initiate');
        }
        if (!$object instanceof \stdClass) {
            throw new GatewayException('KBZ returned an invalid response object.', $kind, $response->getStatusCode(), $kind === 'initiate');
        }

        $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (($body['isSuccess'] ?? true) !== true || ($body['isError'] ?? false) !== false) {
            throw new GatewayException('KBZ rejected the request.', $kind, $response->getStatusCode(), $kind === 'initiate');
        }
        if ($kind !== 'query' && array_key_exists('code', $body) && $body['code'] !== '00') {
            throw new GatewayException('KBZ rejected the request.', $kind, $response->getStatusCode(), $kind === 'initiate');
        }
        if (array_key_exists('data', $body)) {
            if (!$object->data instanceof \stdClass) {
                throw new GatewayException('KBZ returned an invalid data object.', $kind, $response->getStatusCode(), $kind === 'initiate');
            }
            return $body['data'];
        }
        return $body;
    }
}
