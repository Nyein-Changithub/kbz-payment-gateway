<?php

namespace Nca\KbzPaymentGateway;

final class ResponseDecoder implements ResponseDecoderInterface
{
    public function decode(string $raw, string $operation, int $httpStatus): array
    {
        try {
            $object = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new GatewayException('KBZ returned invalid JSON.', $operation, $httpStatus, $operation === 'initiate');
        }
        if (!$object instanceof \stdClass) {
            throw new GatewayException('KBZ returned an invalid response object.', $operation, $httpStatus, $operation === 'initiate');
        }

        $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (($body['isSuccess'] ?? true) !== true || ($body['isError'] ?? false) !== false) {
            throw new GatewayException('KBZ rejected the request.', $operation, $httpStatus, $operation === 'initiate');
        }
        if ($operation !== 'query' && array_key_exists('code', $body) && $body['code'] !== '00') {
            throw new GatewayException('KBZ rejected the request.', $operation, $httpStatus, $operation === 'initiate');
        }
        if (array_key_exists('data', $body)) {
            if (!$object->data instanceof \stdClass) {
                throw new GatewayException('KBZ returned an invalid data object.', $operation, $httpStatus, $operation === 'initiate');
            }
            if ($operation === 'query' && array_key_exists('code', $body) && $body['code'] !== '00') {
                throw new GatewayException('KBZ query envelope is unconfirmed.', $operation, $httpStatus);
            }
            return $body['data'];
        }
        return $body;
    }
}
