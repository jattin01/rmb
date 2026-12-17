<?php

namespace App\Services\Erp;

use RuntimeException;

/** The ERP did not give the records. The message never holds the API key. */
class ErpException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message, (int) $status);
    }
}
