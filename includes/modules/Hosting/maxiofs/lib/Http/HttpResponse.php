<?php
declare(strict_types=1);

namespace Maxiofs\Http;

final class HttpResponse
{
    /** @param array<string,string> $headers */
    public function __construct(public readonly int $status, public readonly array $headers, public readonly string $body)
    {
    }

    /** @return array<mixed> */
    public function json(): array
    {
        if ($this->body === '') {
            return [];
        }
        $d = json_decode($this->body, true);
        return is_array($d) ? $d : ['raw' => mb_substr($this->body, 0, 300)];
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return $v;
            }
        }
        return null;
    }
}
