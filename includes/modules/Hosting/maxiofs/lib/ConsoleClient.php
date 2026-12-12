<?php
declare(strict_types=1);

namespace Maxiofs;

use Maxiofs\Http\HttpResponse;
use Maxiofs\Http\HttpTransport;
use Maxiofs\Http\TransportException;

/** MaxIOFS console API client (/api/v1, JWT). The module's only HTTP access point. */
final class ConsoleClient
{
    /** Waits (s) between retries of an SQLITE_BUSY response: at most 4 retries. */
    private const BUSY_WAITS = [1, 2, 4, 8];

    private ?string $token = null;
    private bool $mustChangePassword = false;
    private readonly string $base;
    private readonly \Closure $sleeper;

    public function __construct(
        private readonly HttpTransport $transport,
        string $baseUrl,
        private readonly string $username,
        #[\SensitiveParameter] private readonly string $password,
        private readonly ModuleLogger $log,
        private readonly int $maxRetries = 3,
        ?\Closure $sleeper = null,
    ) {
        $this->base = rtrim($baseUrl, '/') . '/api/v1';
        $this->sleeper = $sleeper ?? static function (int $s): void { sleep($s); };
    }

    public function username(): string
    {
        return $this->username;
    }

    public function login(): void
    {
        $r = $this->send('POST', '/auth/login', ['username' => $this->username, 'password' => $this->password], false);
        $d = $r->json();
        if ($r->status >= 400) {
            throw MaxiofsError::fromResponse($r, 'Login of account ' . $this->username);
        }
        if (!empty($d['requires_2fa'])) {
            throw new MaxiofsError(MaxiofsError::AUTH,
                'Account ' . $this->username . ' has 2FA enabled: use a service account without 2FA');
        }
        if (empty($d['access_token'])) {
            throw new MaxiofsError(MaxiofsError::AUTH, 'Login response without a token');
        }
        $this->token = (string) $d['access_token'];
        $this->mustChangePassword = !empty($d['must_change_password']);
        $this->log->log('login', ['user' => $this->username, 'must_change_password' => $this->mustChangePassword]);
    }

    /** Version of the MaxIOFS server (GET /version), e.g. "1.12.0"; '' if it does not say. */
    public function serverVersion(): string
    {
        try {
            $v = $this->request('GET', '/version')['version'] ?? '';
        } catch (MaxiofsError $e) {
            if ($e->type === MaxiofsError::NOT_FOUND) {
                return '';   // a server without this route predates the versions the module supports
            }
            throw $e;
        }
        return is_scalar($v) ? trim((string) $v) : '';
    }

    /** True if the last login reported a password to change. */
    public function mustChangePassword(): bool
    {
        return $this->mustChangePassword;
    }

    /** @return array<mixed> unwrapped data */
    public function request(string $method, string $path, #[\SensitiveParameter] ?array $body = null): array
    {
        $r = $this->requestRaw($method, $path, $body);
        if ($r->body === '') {
            return [];
        }
        // A proxy page or a truncated body must never pass for an empty or valid response.
        $d = json_decode($r->body, true);
        if (!is_array($d)) {
            throw new MaxiofsError(MaxiofsError::INVALID, "$method $path: unreadable MaxIOFS response (HTTP {$r->status})", $r->status);
        }
        return self::unwrap($d);
    }

    public function requestRaw(string $method, string $path, #[\SensitiveParameter] ?array $body = null): HttpResponse
    {
        if ($this->token === null) {
            $this->login();
        }
        $r = $this->send($method, $path, $body, true);
        if ($r->status === 401) {
            $this->login();
            $r = $this->send($method, $path, $body, true);
        }
        $this->log->log('api', ['method' => $method, 'path' => $path, 'status' => $r->status]);
        if ($r->status >= 400) {
            throw MaxiofsError::fromResponse($r, "$method $path");
        }
        return $r;
    }

    private function send(string $method, string $path, #[\SensitiveParameter] ?array $body, bool $auth): HttpResponse
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ($auth) {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }
        $payload = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $attempt = 0;
        $busy = 0;
        while (true) {
            try {
                $r = $this->transport->send($method, $this->base . $path, $headers, $payload);
            } catch (TransportException $e) {
                if (!self::isRetriableAfterTransportError($method, $path)) {
                    throw new MaxiofsError(MaxiofsError::NETWORK, sprintf(
                        '%s %s: transport failure, MaxIOFS may have applied the request (not retried, check before trying again)',
                        $method,
                        $path,
                    ), 0, $e);
                }
                if ($attempt++ >= $this->maxRetries) {
                    throw new MaxiofsError(MaxiofsError::NETWORK, $e->getMessage(), 0, $e);
                }
                ($this->sleeper)(2);
                continue;
            }
            if (self::isDatabaseBusy($r) && $busy < count(self::BUSY_WAITS)) {
                // MaxIOFS refused the write (SQLite busy): nothing was applied, retry whatever the method.
                $this->log->log('api.busy_retry', ['method' => $method, 'path' => $path, 'attempt' => $busy + 1]);
                ($this->sleeper)(self::BUSY_WAITS[$busy++]);
                continue;
            }
            if ($r->status !== 503 || $attempt >= $this->maxRetries) {
                return $r;
            }
            $attempt++;
            $wait = (int) ($r->header('Retry-After') ?? 2);
            ($this->sleeper)(max(1, min($wait, 30)));
        }
    }

    /** HTTP 500 "database is locked" / SQLITE_BUSY: the MaxIOFS SQLite database was busy, the request was refused. */
    private static function isDatabaseBusy(HttpResponse $r): bool
    {
        if ($r->status !== 500) {
            return false;
        }
        $b = strtolower($r->body);
        return str_contains($b, 'database is locked') || str_contains($b, 'sqlite_busy');
    }

    /**
     * A transport exception does not say whether the server processed the request:
     * only idempotent methods and login are retried.
     */
    private static function isRetriableAfterTransportError(string $method, string $path): bool
    {
        return in_array($method, ['GET', 'HEAD', 'PUT', 'DELETE'], true)
            || ($method === 'POST' && $path === '/auth/login');
    }

    /** @return array<mixed> */
    private static function unwrap(array $d): array
    {
        for ($i = 0; $i < 2; $i++) {
            if (array_key_exists('success', $d) && array_key_exists('data', $d)) {
                $d = is_array($d['data']) ? $d['data'] : [];
            }
        }
        return $d;
    }
}
