<?php
declare(strict_types=1);

namespace Maxiofs;

use Maxiofs\Http\HttpResponse;
use Maxiofs\Http\HttpTransport;
use Maxiofs\Http\TransportException;

/**
 * Minimal S3 client (Signature V4, path-style URLs) for the legal hold operations of the module: list object
 * versions, read a legal hold or a retention, release a legal hold. The secret key is only used to sign; it never
 * appears in an error message.
 */
final class S3Client
{
    private const REGION = 'us-east-1';
    private const NS = 'http://s3.amazonaws.com/doc/2006-03-01/';

    private readonly string $endpoint;
    private readonly \Closure $clock;

    public function __construct(
        private readonly HttpTransport $transport,
        string $endpoint,
        private readonly string $accessKey,
        #[\SensitiveParameter] private readonly string $secretKey,
        ?\Closure $clock = null,
    ) {
        $this->endpoint = rtrim($endpoint, '/');
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** Whether Object Lock is enabled on the bucket (GET ?object-lock). */
    public function objectLockEnabled(string $bucket): bool
    {
        $x = $this->xml($this->send('GET', $bucket, null, ['object-lock' => ''], null, true));
        return $x !== null && strcasecmp((string) ($x->ObjectLockEnabled ?? ''), 'Enabled') === 0;
    }

    /**
     * One page of object versions, delete markers left out.
     * @return array{versions: list<array{key:string,versionId:string}>, next: ?array{key:string,versionId:string}}
     */
    public function listVersions(string $bucket, ?string $keyMarker, ?string $versionIdMarker, int $max = 1000): array
    {
        $q = ['versions' => '', 'max-keys' => (string) $max];
        if ($keyMarker !== null && $keyMarker !== '') {
            $q['key-marker'] = $keyMarker;
            if ($versionIdMarker !== null && $versionIdMarker !== '') {
                $q['version-id-marker'] = $versionIdMarker;
            }
        }
        $x = $this->xml($this->send('GET', $bucket, null, $q));
        $versions = [];
        foreach ($x?->Version ?? [] as $v) {
            $versions[] = ['key' => (string) $v->Key, 'versionId' => (string) $v->VersionId];
        }
        $next = null;
        if ($x !== null && strcasecmp((string) $x->IsTruncated, 'true') === 0) {
            $next = ['key' => (string) $x->NextKeyMarker, 'versionId' => (string) $x->NextVersionIdMarker];
        }
        return ['versions' => $versions, 'next' => $next];
    }

    /** Whether this object version is under legal hold (absent hold = false). */
    public function legalHold(string $bucket, string $key, string $versionId): bool
    {
        $x = $this->xml($this->send('GET', $bucket, $key, ['legal-hold' => '', 'versionId' => $versionId], null, true));
        return $x !== null && strtoupper((string) $x->Status) === 'ON';
    }

    /** @return ?array{mode:string,until:string} retention of this object version, null if none */
    public function retention(string $bucket, string $key, string $versionId): ?array
    {
        $x = $this->xml($this->send('GET', $bucket, $key, ['retention' => '', 'versionId' => $versionId], null, true));
        if ($x === null || (string) $x->Mode === '') {
            return null;
        }
        return ['mode' => strtoupper((string) $x->Mode), 'until' => (string) $x->RetainUntilDate];
    }

    /** Puts a legal hold ON or OFF on one object version. */
    public function setLegalHold(string $bucket, string $key, string $versionId, bool $on): void
    {
        $body = '<LegalHold xmlns="' . self::NS . '"><Status>' . ($on ? 'ON' : 'OFF') . '</Status></LegalHold>';
        $this->send('PUT', $bucket, $key, ['legal-hold' => '', 'versionId' => $versionId], $body);
    }

    /**
     * Signed request. A 404 answers null when $notFoundIsEmpty (no configuration, no hold, no retention).
     * @param array<string,string> $query
     */
    private function send(string $method, string $bucket, ?string $key, array $query, ?string $body = null,
        bool $notFoundIsEmpty = false): ?HttpResponse
    {
        $path = '/' . rawurlencode($bucket) . ($key === null ? '' : '/' . str_replace('%2F', '/', rawurlencode($key)));
        ksort($query);
        $qs = implode('&', array_map(static fn ($k, $v) => rawurlencode((string) $k) . '=' . rawurlencode((string) $v),
            array_keys($query), $query));
        $payload = $body ?? '';
        $now = ($this->clock)();
        $amzDate = gmdate('Ymd\THis\Z', $now);
        $day = substr($amzDate, 0, 8);
        $host = (string) parse_url($this->endpoint, PHP_URL_HOST);
        $port = parse_url($this->endpoint, PHP_URL_PORT);
        $scheme = strtolower((string) parse_url($this->endpoint, PHP_URL_SCHEME));
        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null; // curl leaves a default port out of the Host header
        }
        $headers = ['host' => $port === null ? $host : $host . ':' . $port, 'x-amz-content-sha256' => hash('sha256', $payload),
            'x-amz-date' => $amzDate];
        if ($body !== null) {
            $headers['content-md5'] = base64_encode(md5($body, true));
        }
        ksort($headers);
        $signed = implode(';', array_keys($headers));
        $canonical = implode("\n", [$method, $path, $qs,
            implode('', array_map(static fn ($k, $v) => $k . ':' . trim($v) . "\n", array_keys($headers), $headers)),
            $signed, $headers['x-amz-content-sha256']]);
        $scope = $day . '/' . self::REGION . '/s3/aws4_request';
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]);
        $k = 'AWS4' . $this->secretKey;
        foreach ([$day, self::REGION, 's3', 'aws4_request'] as $part) {
            $k = hash_hmac('sha256', $part, $k, true);
        }
        $out = $headers;
        unset($out['host']);
        $out['Authorization'] = sprintf('AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $this->accessKey, $scope, $signed, hash_hmac('sha256', $toSign, $k));
        $where = $bucket . ($key === null ? '' : '/' . $key);
        try {
            $r = $this->transport->send($method, $this->endpoint . $path . ($qs === '' ? '' : '?' . $qs), $out, $body);
        } catch (TransportException $e) {
            throw new MaxiofsError(MaxiofsError::NETWORK, "S3 $method $where: network error", 0, $e);
        }
        if ($r->status === 404 && $notFoundIsEmpty) {
            return null;
        }
        if ($r->status >= 400) {
            $code = $this->xml($r)?->Code;
            $type = match (true) {
                $r->status === 403 => MaxiofsError::ACCESS_DENIED,
                $r->status === 404 => MaxiofsError::NOT_FOUND,
                $r->status === 503 => MaxiofsError::UNAVAILABLE,
                default => MaxiofsError::INVALID,
            };
            $text = $code !== null && (string) $code !== '' ? (string) $code : 'HTTP ' . $r->status;
            throw new MaxiofsError($type, "S3 $method $where: " . str_replace($this->secretKey, '***', $text), $r->status);
        }
        return $r;
    }

    private function xml(?HttpResponse $r): ?\SimpleXMLElement
    {
        if ($r === null || trim($r->body) === '') {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        try {
            $x = simplexml_load_string($r->body, \SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        return $x === false ? null : $x;
    }
}
