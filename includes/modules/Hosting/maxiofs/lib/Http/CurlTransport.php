<?php
declare(strict_types=1);

namespace Maxiofs\Http;

final class CurlTransport implements HttpTransport
{
    public function __construct(private readonly int $timeout = 30, private readonly bool $verifyTls = true)
    {
    }

    public function send(string $method, string $url, array $headers, #[\SensitiveParameter] ?string $body): HttpResponse
    {
        $h = curl_init($url);
        if ($h === false) {
            throw new TransportException('Network error to MaxIOFS: cannot initialize cURL');
        }
        try {
            return $this->exec($h, $method, $headers, $body);
        } finally {
            curl_close($h);
        }
    }

    /** @param array<string,string> $headers */
    private function exec(\CurlHandle $h, string $method, array $headers, #[\SensitiveParameter] ?string $body): HttpResponse
    {
        $respHeaders = [];
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        curl_setopt_array($h, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_SSL_VERIFYPEER => $this->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $this->verifyTls ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
            // HTTP(S) only: a mistyped server URL (file://, dict://, gopher://...) is never followed.
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders): int {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $respHeaders[trim(substr($line, 0, $p))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($h, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($h);
        if ($out === false) {
            throw new TransportException('Network error to MaxIOFS: ' . curl_error($h));
        }
        $status = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        return new HttpResponse($status, $respHeaders, (string) $out);
    }
}
