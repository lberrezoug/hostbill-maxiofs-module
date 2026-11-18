<?php
declare(strict_types=1);

namespace Maxiofs;

/**
 * File log in Monolog LineFormatter format, read by the HostBill "System Logs" viewer:
 * `[Y-m-d H:i:s] MaxIOFS.LEVEL: message {json context} []`.
 * The context always goes through Redactor. Never throws: a failure is remembered (failed()).
 */
final class FileLogger implements ModuleLogger
{
    public const DEFAULT_PATH = '/home/hostbill/templates_c/maxiofs.log';

    private bool $failed = false;

    public function __construct(private readonly string $path = self::DEFAULT_PATH)
    {
    }

    public function path(): string
    {
        return $this->path;
    }

    public function failed(): bool
    {
        return $this->failed;
    }

    /** @param array<string,mixed> $context */
    public function log(string $action, array $context = []): void
    {
        $result = $context['result'] ?? null;
        $level = match (true) {
            $action === 'alert', $result === 'refused' => 'WARNING',
            $result === 'error' => 'ERROR',
            default => 'INFO',
        };
        $this->write($level, $action, $context);
    }

    /** @param mixed $context array, or scalar value wrapped in {"value": ...} */
    public function write(string $level, string $message, mixed $context = []): void
    {
        try {
            if (!is_array($context)) {
                $context = ['value' => $context];
            }
            $json = json_encode(Redactor::redact($context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
                | JSON_HEX_TAG | JSON_HEX_AMP);
            $line = sprintf('[%s] MaxIOFS.%s: %s %s []%s', date('Y-m-d H:i:s'), $level,
                Redactor::redact($message), $json === false ? '{}' : $json, PHP_EOL);
            $existed = is_file($this->path);
            if (@file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX) === false) {
                $this->failed = true;
                return;
            }
            if (!$existed) {
                @chmod($this->path, 0660);
            }
        } catch (\Throwable) {
            $this->failed = true;
        }
    }
}
