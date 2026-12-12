<?php
declare(strict_types=1);

namespace Tests\Support;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\ConsoleClient;
use Maxiofs\Http\CurlTransport;
use Maxiofs\MaxiofsError;
use Maxiofs\NullLogger;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;

/** Access to the local lab for the integration tests and the matrix. No secret displayed. */
final class LabEnv
{
    /** Console API of the lab: LAB_CONSOLE, default http://127.0.0.1:9081. */
    public static function consoleUrl(): string
    {
        return rtrim((string) (getenv('LAB_CONSOLE') ?: 'http://127.0.0.1:9081'), '/');
    }

    /** S3 endpoint of the lab, host:port: LAB_S3, default 127.0.0.1:9080. */
    public static function s3Host(): string
    {
        return (string) (getenv('LAB_S3') ?: '127.0.0.1:9080');
    }

    public static function secrets(): array
    {
        $f = (string) (getenv('LAB_SECRET_FILE') ?: dirname(__DIR__, 2) . '/lab/lab.secret');
        return is_file($f) ? (array) json_decode((string) file_get_contents($f), true) : [];
    }

    public static function skipIfNoLab(TestCase $t): void
    {
        $s = self::secrets();
        $u = parse_url(self::consoleUrl());
        $up = @fsockopen((string) ($u['host'] ?? '127.0.0.1'), (int) ($u['port'] ?? 80), $e, $m, 1);
        if (!$up || empty($s['svc_password'])) {
            $t->markTestSkipped('Lab not running: cd lab && docker compose up -d && python3 -I lab/bootstrap.py');
        }
        fclose($up);
    }

    public static function adminClient(): ConsoleClient
    {
        return new ConsoleClient(new CurlTransport(20, false), self::consoleUrl(), 'svc-hostbill',
            (string) self::secrets()['svc_password'], new NullLogger(), 3);
    }

    /** Console client of a LAB user (the service customer, or a user they created). */
    public static function console(string $user, #[\SensitiveParameter] string $password): ConsoleClient
    {
        return new ConsoleClient(new CurlTransport(20, false), self::consoleUrl(), $user, $password, new NullLogger(), 3);
    }

    /**
     * Attempts a console login that is expected to fail; returns the MaxIOFS error type, or null if it succeeded.
     * MaxIOFS limits login failures to 5 per minute and per IP (internal/auth/manager.go:304,
     * console_api.go:715-722): on a 429, wait for the end of the window and retry once.
     */
    public static function loginRefusal(string $user, #[\SensitiveParameter] string $password): ?string
    {
        for ($i = 0; $i < 2; $i++) {
            try {
                self::console($user, $password)->login();
                return null;
            } catch (MaxiofsError $e) {
                if ($e->httpStatus !== 429 || $i > 0) {
                    return $e->type;
                }
                sleep(61);
            }
        }
        return null;
    }

    /**
     * Logs a LAB user in through the console API and returns the JWT (not exposed by ConsoleClient). The caller
     * must not print it.
     */
    public static function consoleToken(string $user, #[\SensitiveParameter] string $password): string
    {
        [$st, $body] = self::consoleCall('', 'POST', '/auth/login', json_encode(['username' => $user, 'password' => $password]));
        $d = json_decode($body, true);
        $token = is_array($d) ? (string) ($d['access_token'] ?? $d['data']['access_token'] ?? '') : '';
        if ($st !== 200 || $token === '') {
            throw new \RuntimeException("console login: HTTP $st");
        }
        return $token;
    }

    /**
     * Raw console API call (/api/v1), for what ConsoleClient does not carry: raw upload bodies, XML lifecycle.
     * @return array{0:int,1:string} status, body
     */
    public static function consoleCall(#[\SensitiveParameter] string $token, string $method, string $path,
        #[\SensitiveParameter] ?string $body = null, string $contentType = 'application/json'): array
    {
        $ch = curl_init(self::consoleUrl() . '/api/v1' . $path);
        $h = ['Content-Type: ' . $contentType];
        if ($token !== '') {
            $h[] = 'Authorization: Bearer ' . $token;
        }
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, is_string($out) ? $out : ''];
    }

    /**
     * MaxIOFS ID of a user, looked up by name (GET /users as global admin); null if no user has that name.
     * Users created by MaxIOFS 1.12 have an ID that differs from their name.
     */
    public static function userId(string $username): ?string
    {
        foreach (self::adminClient()->request('GET', '/users') as $u) {
            if (is_array($u) && ($u['username'] ?? null) === $username) {
                return (string) $u['id'];
            }
        }
        return null;
    }

    /** HostBill client id used by every LAB service (tenant "hbtest-<client id>-<sid>"). */
    public const CLIENT_ID = '9001';

    /** ServiceManager v2 against the LAB, with the service account (global admin). */
    public static function manager(Config $c, ?ClientProfile $profile = null): ServiceManager
    {
        return new ServiceManager(self::adminClient(), $c, new NullLogger(), null, 60, $profile ?? new ClientProfile(clientId: self::CLIENT_ID));
    }

    /** Unique service identifier per run (numeric: tenant "hbtest-<client id>-<sid>"). */
    public static function uniqueServiceId(): string
    {
        return '9' . substr((string) hrtime(true), -8);
    }

    /**
     * S3 request signed with SigV4 (path style, region us-east-1, without a streamed signed payload).
     * Used where aws-cli does not fit: lowercase x-amz-bypass-governance-retention header ("true"),
     * the only value honored by MaxIOFS (pkg/s3compat/handler.go:1655, object_ops.go:136).
     * @param array<string,string> $query
     * @param array<string,string> $headers additional x-amz-* headers (lowercase names)
     * @return array{0:int,1:string,2:array<string,string>} status, body, headers (lowercase names)
     */
    public static function s3(string $ak, #[\SensitiveParameter] string $sk, string $method, string $path,
        array $query = [], array $headers = [], string $body = ''): array
    {
        $now = gmdate('Ymd\THis\Z');
        $day = substr($now, 0, 8);
        $hash = hash('sha256', $body);
        $h = ['host' => self::s3Host(), 'x-amz-date' => $now, 'x-amz-content-sha256' => $hash] + $headers;
        ksort($h);
        $signed = implode(';', array_keys($h));
        $canonHeaders = '';
        foreach ($h as $k => $v) {
            $canonHeaders .= $k . ':' . trim($v) . "\n";
        }
        ksort($query);
        $qs = [];
        foreach ($query as $k => $v) {
            $qs[] = rawurlencode($k) . '=' . rawurlencode($v);
        }
        $qs = implode('&', $qs);
        $scope = "$day/us-east-1/s3/aws4_request";
        $canon = implode("\n", [$method, $path, $qs, $canonHeaders, $signed, $hash]);
        $sts = implode("\n", ['AWS4-HMAC-SHA256', $now, $scope, hash('sha256', $canon)]);
        $key = 'AWS4' . $sk;
        foreach ([$day, 'us-east-1', 's3', 'aws4_request'] as $p) {
            $key = hash_hmac('sha256', $p, $key, true);
        }
        $auth = sprintf('AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $ak, $scope, $signed, hash_hmac('sha256', $sts, $key));
        $lines = ['Authorization: ' . $auth];
        foreach ($h as $k => $v) {
            if ($k !== 'host') {
                $lines[] = "$k: $v";
            }
        }
        $resp = [];
        $ch = curl_init('http://' . self::s3Host() . $path . ($qs !== '' ? '?' . $qs : ''));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$resp): int {
                $p = explode(':', $line, 2);
                if (count($p) === 2) {
                    $resp[strtolower(trim($p[0]))] = trim($p[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, is_string($out) ? $out : '', $resp];
    }

    /** Code and message of an XML S3 error ("Code: message"), '' if absent. */
    public static function s3Error(string $xml): string
    {
        $code = preg_match('#<Code>(.*?)</Code>#s', $xml, $m) === 1 ? $m[1] : '';
        $msg = preg_match('#<Message>(.*?)</Message>#s', $xml, $m) === 1 ? $m[1] : '';
        return trim($code . ($msg !== '' ? ' : ' . mb_substr($msg, 0, 100) : ''));
    }

    /**
     * Repeats $probe (which returns an HTTP status) until $want is obtained, at most 8 attempts one second apart:
     * a user status change may take a moment to apply on the S3 side.
     */
    public static function waitStatus(callable $probe, int $want): int
    {
        for ($i = 0; $i < 8; $i++) {
            $st = (int) $probe();
            if ($st === $want) {
                return $st;
            }
            sleep(1);
        }
        return $st;
    }
}
