<?php

namespace PawPayments\Sdk\Exception;

/**
 * A request Webhook::verifyRequest() refused, with the HTTP status to answer
 * it with: 503 while the API key is empty, 400 for an empty body or a signed
 * body that is not a JSON object, 401 for a missing or wrong signature.
 */
class WebhookVerificationException extends \InvalidArgumentException
{
    private int $httpStatus;

    public function __construct(string $message, int $httpStatus, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->httpStatus = $httpStatus;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}
