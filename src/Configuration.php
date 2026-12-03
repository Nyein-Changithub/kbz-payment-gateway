<?php
namespace Nca\KbzPaymentGateway;

final class Configuration
{
    public const UAT = 'https://paymentaggregatoruat.kbzbank.com';
    public const PRODUCTION = 'https://paymentaggregatorprod.kbzbank.com';
    public const CHANNELS = ['1' => 'KBZPAY', '2' => 'MMQR', '3' => 'DIRECTPAY', '4' => 'MPU', '5' => 'CYBERSOURCE'];
    private array $values;
    private const PATHS = [
        'token' => '/api/auth/request-token',
        'initiate' => '/api/pg/InitiatePaymentTransaction',
        'query' => '/api/payment/query',
    ];

    public function __construct(array $values)
    {
        $this->values = $values;
        $base = rtrim((string) ($values['KBZPG_BASE_URL'] ?? self::UAT), '/');
        if (!in_array($base, [self::UAT, self::PRODUCTION], true)) {
            throw new \InvalidArgumentException('KBZPG_BASE_URL must be the documented UAT or production origin.');
        }
        $this->values['KBZPG_BASE_URL'] = $base;
        $this->httpOptions();
        foreach (array_keys(self::PATHS) as $kind) {
            $this->endpoint($kind);
        }
    }

    public function value(string $key): string
    {
        return (string) ($this->values[$key] ?? '');
    }

    public function flag(string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $this->values) || $this->values[$key] === null)
            return $default;
        $value = filter_var($this->values[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($value === null)
            throw new \InvalidArgumentException('Invalid boolean: ' . $key);
        return $value;
    }

    public function enabled(): bool
    {
        return $this->flag('KBZPG_ENABLED', true);
    }

    public function endpoint(string $kind): string
    {
        if (!isset(self::PATHS[$kind]))
            throw new \InvalidArgumentException('Unknown endpoint.');
        $key = ['token' => 'TOKEN', 'initiate' => 'INITIATE_PAYMENT', 'query' => 'QUERY_PAYMENT'][$kind];
        $url = $this->value('KBZPG_' . $key . '_URL') ?: $this->value('KBZPG_BASE_URL') . self::PATHS[$kind];
        $parts = parse_url($url);
        if (
            !$parts || ($parts['scheme'] ?? '') !== 'https' ||
            ($parts['host'] ?? '') !== parse_url($this->value('KBZPG_BASE_URL'), PHP_URL_HOST) ||
            ($parts['path'] ?? '') !== self::PATHS[$kind] ||
            isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new \InvalidArgumentException('Invalid or mixed-environment KBZ endpoint: ' . $kind);
        }
        return $url;
    }

    public function checkoutOption(): string
    {
        $explicit = trim($this->value('KBZPG_CHECKOUT_OPTION'));
        if ($explicit !== '')
            return self::normalizeCheckoutOption($explicit);
        $channels = self::CHANNELS;
        $selected = [];
        foreach ($channels as $id => $name) {
            if ($this->flag('KBZPG_' . $name . '_ENABLED', $name === 'MMQR'))
                $selected[] = $id;
        }
        if (!$selected)
            throw new \InvalidArgumentException('Enable at least one payment channel.');
        return implode(',', $selected);
    }

    public static function normalizeCheckoutOption(string $option): string
    {
        $items = array_values(array_unique(array_map('trim', explode(',', $option))));
        if ($items === ['0'])
            return '0';
        if (!$items || array_diff($items, array_map('strval', array_keys(self::CHANNELS)))) {
            throw new \InvalidArgumentException('Checkout option must be 0 alone or channels 1-5.');
        }
        sort($items, SORT_NUMERIC);
        return implode(',', $items);
    }

    public function httpOptions(): array
    {
        $options = [];
        foreach (['timeout' => ['KBZPG_TIMEOUT', 20], 'connect_timeout' => ['KBZPG_CONNECT_TIMEOUT', 10]] as $name => [$key, $default]) {
            $raw = $this->values[$key] ?? $default;
            if (!is_numeric($raw) || !is_finite((float) $raw) || (float) $raw <= 0) {
                throw new \InvalidArgumentException($key . ' must be a positive number of seconds.');
            }
            $options[$name] = (float) $raw;
        }
        if ($options['connect_timeout'] > $options['timeout']) {
            throw new \InvalidArgumentException('KBZPG_CONNECT_TIMEOUT cannot exceed KBZPG_TIMEOUT.');
        }
        return $options + ['allow_redirects' => false, 'http_errors' => false, 'verify' => true];
    }

    public function validCheckoutUrl(string $url): bool
    {
        $parts = parse_url($url);
        return !preg_match('/[\\x00-\\x20\\\\<>"]/', $url) && $parts && ($parts['scheme'] ?? '') === 'https' &&
            ($parts['host'] ?? '') === parse_url($this->value('KBZPG_BASE_URL'), PHP_URL_HOST) &&
            !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']);
    }
}
