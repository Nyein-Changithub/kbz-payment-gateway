<?php
namespace Nca\KbzPaymentGateway;

interface ResponseDecoderInterface
{
    public function decode(string $body, string $operation, int $httpStatus): array;
}
