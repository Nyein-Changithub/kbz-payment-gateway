<?php
namespace Nca\KbzPaymentGateway;

final class WebhookVerifier
{
    public function __construct(private Configuration $config)
    {
    }

    public function verify(string $rawBody, string $timestamp, string $signature, ?int $now = null): array
    {
        $secret = $this->config->value('KBZPG_WEBHOOK_SECRET');
        if (
            $secret === '' || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?(?:Z|\+00:00)$/D', $timestamp) ||
            !preg_match('/^[a-fA-F0-9]{64}$/D', $signature)
        )
            throw new GatewayException('Invalid webhook authentication.');
        try {
            $sent = new \DateTimeImmutable($timestamp);
            $errors = \DateTimeImmutable::getLastErrors();
        } catch (\Exception $e) {
            throw new GatewayException('Invalid webhook timestamp.');
        }
        if (
            ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) ||
            abs(($now ?? time()) - $sent->getTimestamp()) > 300 ||
            !hash_equals(hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret), strtolower($signature))
        ) {
            throw new GatewayException('Invalid or expired webhook signature.');
        }
        try {
            $data = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new GatewayException('Invalid webhook JSON.');
        }
        if (!is_array($data))
            throw new GatewayException('Invalid webhook payload.');
        foreach (['MerchantOrderId', 'Code', 'Status', 'PgTxnId', 'PgMerchantId'] as $field) {
            if (!is_string($data[$field] ?? null) || trim($data[$field]) === '')
                throw new GatewayException('Missing webhook field: ' . $field);
        }
        if ($this->config->value('KBZPG_CLIENT_ID') === '' || !hash_equals($this->config->value('KBZPG_CLIENT_ID'), $data['PgMerchantId'])) {
            throw new GatewayException('Webhook merchant mismatch.');
        }
        return $data;
    }

    public static function successful(array $verified): bool
    {
        return ($verified['Code'] ?? null) === '00' && ($verified['Status'] ?? null) === 'Success';
    }
}
