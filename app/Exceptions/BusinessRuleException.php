<?php

namespace App\Exceptions;

use RuntimeException;

class BusinessRuleException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $context = [],
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }

    public static function make(string $errorCode, string $message, array $context = [], int $status = 422): static
    {
        return new static($errorCode, $message, $context, $status);
    }
}