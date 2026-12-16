<?php

namespace App\Services\CustomerApp;

use RuntimeException;

/**
 * A rule the customer broke (wrong code, order not his, ...). Rendered by the customer controllers as
 * {code, message, fields?, ...extra}.
 */
class CustomerAppException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public function toResponse()
    {
        $body = ['code' => $this->errorCode, 'message' => $this->getMessage()];
        if ($this->errorCode === 'VALIDATION_ERROR') {
            $body['fields'] = $this->extra;
        } else {
            $body += $this->extra;
        }

        return response()->json($body, $this->status);
    }
}
