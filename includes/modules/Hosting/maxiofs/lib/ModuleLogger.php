<?php
declare(strict_types=1);

namespace Maxiofs;

interface ModuleLogger
{
    /** @param array<string,mixed> $context  Always passed through Redactor by the implementation. */
    public function log(string $action, array $context = []): void;
}
