<?php
namespace Nca\KbzPaymentGateway;

class GatewayException extends \RuntimeException
{
    private ?string $operation;
    private ?int $httpStatus;
    private bool $uncertain;

    public function __construct(string $message, ?string $operation = null, ?int $httpStatus = null, bool $uncertain = false)
    {
        parent::__construct($message);
        $this->operation = $operation;
        $this->httpStatus = $httpStatus;
        $this->uncertain = $uncertain;
    }

    public function operation(): ?string
    {
        return $this->operation;
    }
    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function paymentStateUncertain(): bool
    {
        return $this->uncertain;
    }
}
