<?php
declare(strict_types=1);

namespace Maxiofs\Http;

interface HttpTransport
{
    /** @param array<string,string> $headers */
    public function send(string $method, string $url, array $headers, #[\SensitiveParameter] ?string $body): HttpResponse;
}
