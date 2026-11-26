<?php

namespace App\Services\Nas;

use Illuminate\Support\Facades\Log;
use Throwable;

class NasLogger
{
    public function __construct(
        protected ?NasConfig $config = null,
    ) {
        $this->config ??= new NasConfig();
    }

    public function debug(string $operation, string $message, array $context = []): void
    {
        if (! $this->config->debug) {
            return;
        }

        $this->write('debug', $operation, $message, $context);
    }

    public function info(string $operation, string $message, array $context = []): void
    {
        if (! $this->config->debug) {
            return;
        }

        $this->write('info', $operation, $message, $context);
    }

    public function warning(string $operation, string $message, array $context = []): void
    {
        $this->write('warning', $operation, $message, $context);
    }

    public function error(string $operation, string $message, array $context = []): void
    {
        $this->write('error', $operation, $message, $context);
    }

    protected function write(string $level, string $operation, string $message, array $context = []): void
    {
        $formattedMessage = "[NAS:{$operation}] {$message}";

        try {
            $channel = $this->config->logChannel;
            if (config("logging.channels.{$channel}")) {
                Log::channel($channel)->{$level}($formattedMessage, $context);

                return;
            }
        } catch (Throwable) {
            // Fallback ke default log channel jika channel custom belum ter-load
        }

        Log::{$level}($formattedMessage, $context);
    }
}
