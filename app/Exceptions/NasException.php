<?php

namespace App\Exceptions;

use Exception;
use Throwable;

class NasException extends Exception
{
    public function __construct(
        string $message,
        public readonly int|string|null $nasErrorCode = null,
        public readonly string $nasContext = 'filestation',
        public readonly ?string $nasPath = null,
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, is_numeric($nasErrorCode) ? (int) $nasErrorCode : 0, $previous);
    }

    /**
     * Structured context array for logging and debugging.
     */
    public function toDebugContext(): array
    {
        return array_filter([
            'nas_error_code' => $this->nasErrorCode,
            'nas_context'    => $this->nasContext,
            'nas_path'       => $this->nasPath,
            'details'        => $this->details ?: null,
        ], static fn ($value) => $value !== null);
    }
}
