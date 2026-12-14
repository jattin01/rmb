<?php

namespace App\Services\DriverApp;

use RuntimeException;

/**
 * A rule the driver broke (wrong code, wrong truck, ...). Rendered by the driver controllers as
 * {code, message, fields?, ...extra}.
 */
class DriverAppException extends RuntimeException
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
