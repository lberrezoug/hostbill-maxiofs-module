<?php
declare(strict_types=1);

namespace Maxiofs;

final class NullLogger implements ModuleLogger
{
    public function log(string $action, array $context = []): void
    {
    }
}
