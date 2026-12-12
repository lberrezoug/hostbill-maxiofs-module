<?php
declare(strict_types=1);

namespace Tests\Support;

use Maxiofs\Http\HttpResponse;
use Maxiofs\Http\HttpTransport;

final class FakeTransport implements HttpTransport
{
    /** @var list<array{0:int,1:string,2:array<string,string>}|\RuntimeException> */
    private array $queue = [];
    /** @var list<array{method:string,url:string,headers:array<string,string>,body:?array}> */
    public array $requests = [];

    public function queue(int $status, array|string $body, array $headers = []): self
    {
        $this->queue[] = [$status, is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body, $headers];
        return $this;
    }

    /** Next request: throws this transport exception (simulated network error). */
    public function queueException(\RuntimeException $e): self
    {
        $this->queue[] = $e;
        return $this;
    }

    public function send(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers,
            'body' => $body === null ? null : json_decode($body, true)];
        if ($this->queue === []) {
            throw new \LogicException("Unexpected request: $method $url");
        }
        $next = array_shift($this->queue);
        if ($next instanceof \RuntimeException) {
            throw $next;
        }
        [$s, $b, $h] = $next;
        return new HttpResponse($s, $h, $b);
    }

    public function remaining(): int
    {
        return count($this->queue);
    }
}
