<?php
declare(strict_types=1);

namespace Maxiofs\Http;

/** Transport failure (network, TLS, timeout): the request may or may not have reached MaxIOFS. */
final class TransportException extends \RuntimeException
{
}
