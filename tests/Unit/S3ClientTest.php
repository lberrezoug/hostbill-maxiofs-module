<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\MaxiofsError;
use Maxiofs\S3Client;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

/** S3 client used to read and release legal holds (SigV4, path-style). */
final class S3ClientTest extends TestCase
{
    private const SECRET = 'S3cr3t-K3y-Never-Logged-0123456789abcd';

    private FakeTransport $t;
    private S3Client $s3;

    protected function setUp(): void
    {
        $this->t = new FakeTransport();
        $this->s3 = new S3Client($this->t, 'https://s3.example/', 'AKTEST', self::SECRET, static fn (): int => 1797000000);
    }

    private function last(): array
    {
        return $this->t->requests[count($this->t->requests) - 1];
    }

    private function auth(): string
    {
        return (string) $this->last()['headers']['Authorization'];
    }

    public function testSignsRequestsWithSigV4(): void
    {
        $this->t->queue(200, '<LegalHold><Status>OFF</Status></LegalHold>');
        $this->s3->legalHold('bkt', 'f.txt', 'v1');
        $first = $this->auth();
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKTEST/20261211/us-east-1/s3/aws4_request', $first);
        $this->assertStringContainsString('SignedHeaders=host;x-amz-content-sha256;x-amz-date', $first);
        $this->assertMatchesRegularExpression('/Signature=[0-9a-f]{64}\z/', $first);
        $this->assertSame('20261211T144000Z', $this->last()['headers']['x-amz-date']);
        $this->t->queue(200, '<LegalHold><Status>OFF</Status></LegalHold>');
        $this->s3->legalHold('bkt', 'f.txt', 'v1');
        $this->assertSame($first, $this->auth());
    }

    public function testSignsKeysWithSpecialCharacters(): void
    {
        $this->t->queue(200, '<LegalHold><Status>ON</Status></LegalHold>');
        $this->s3->legalHold('bkt', 'dir/a b+c-é.txt', 'v+1');
        $this->assertSame('https://s3.example/bkt/dir/a%20b%2Bc-%C3%A9.txt?legal-hold=&versionId=v%2B1', $this->last()['url']);
    }

    private const PAGE = '<?xml version="1.0" encoding="UTF-8"?>
<ListVersionsResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Name>bkt</Name><IsTruncated>true</IsTruncated>
<NextKeyMarker>b.txt</NextKeyMarker><NextVersionIdMarker>v9</NextVersionIdMarker>
<Version><Key>a.txt</Key><VersionId>v1</VersionId><IsLatest>true</IsLatest></Version>
<DeleteMarker><Key>a.txt</Key><VersionId>dm1</VersionId></DeleteMarker>
<Version><Key>b.txt</Key><VersionId>v9</VersionId><IsLatest>true</IsLatest></Version>
</ListVersionsResult>';

    public function testListVersionsParsesPageAndNext(): void
    {
        $this->t->queue(200, self::PAGE);
        $r = $this->s3->listVersions('bkt', 'a.txt', 'v0', 1000);
        $this->assertSame([['key' => 'a.txt', 'versionId' => 'v1'], ['key' => 'b.txt', 'versionId' => 'v9']], $r['versions']);
        $this->assertSame(['key' => 'b.txt', 'versionId' => 'v9'], $r['next']);
        $this->assertSame('https://s3.example/bkt?key-marker=a.txt&max-keys=1000&version-id-marker=v0&versions=', $this->last()['url']);
    }

    public function testDeleteMarkersAreIgnored(): void
    {
        $this->t->queue(200, self::PAGE);
        $keys = array_column($this->s3->listVersions('bkt', null, null)['versions'], 'versionId');
        $this->assertNotContains('dm1', $keys);
        $this->assertSame('https://s3.example/bkt?max-keys=1000&versions=', $this->last()['url']);
    }

    public function testLastPageHasNoNext(): void
    {
        $this->t->queue(200, '<ListVersionsResult><IsTruncated>false</IsTruncated></ListVersionsResult>');
        $this->assertSame(['versions' => [], 'next' => null], $this->s3->listVersions('bkt', null, null));
    }

    public function testLegalHoldOnAndAbsent(): void
    {
        $this->t->queue(200, '<?xml version="1.0"?><LegalHold><Status>ON</Status></LegalHold>');
        $this->assertTrue($this->s3->legalHold('bkt', 'k', 'v'));
        $this->t->queue(404, '<Error><Code>NoSuchObjectLockConfiguration</Code></Error>');
        $this->assertFalse($this->s3->legalHold('bkt', 'k', 'v'));
    }

    public function testRetentionParsed(): void
    {
        $this->t->queue(200, '<Retention><Mode>COMPLIANCE</Mode><RetainUntilDate>2031-03-14T00:00:00Z</RetainUntilDate></Retention>');
        $this->assertSame(['mode' => 'COMPLIANCE', 'until' => '2031-03-14T00:00:00Z'], $this->s3->retention('bkt', 'k', 'v'));
        $this->t->queue(404, '<Error><Code>NoSuchObjectLockConfiguration</Code></Error>');
        $this->assertNull($this->s3->retention('bkt', 'k', 'v'));
    }

    public function testSetLegalHoldSendsMd5AndBody(): void
    {
        $this->t->queue(200, '');
        $this->s3->setLegalHold('bkt', 'k', 'v', false);
        $body = '<LegalHold xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Status>OFF</Status></LegalHold>';
        $r = $this->last();
        $this->assertSame('PUT', $r['method']);
        $this->assertSame(base64_encode(md5($body, true)), $r['headers']['content-md5']);
        $this->assertSame(hash('sha256', $body), $r['headers']['x-amz-content-sha256']);
        $this->assertStringContainsString('SignedHeaders=content-md5;host;', $this->auth());
    }

    public function testObjectLockDisabledBucket(): void
    {
        $this->t->queue(404, '<Error><Code>ObjectLockConfigurationNotFoundError</Code></Error>');
        $this->assertFalse($this->s3->objectLockEnabled('bkt'));
        $this->t->queue(200, '<ObjectLockConfiguration><ObjectLockEnabled>Enabled</ObjectLockEnabled></ObjectLockConfiguration>');
        $this->assertTrue($this->s3->objectLockEnabled('bkt'));
    }

    public function testErrorsNeverContainTheSecret(): void
    {
        $this->t->queue(403, '<Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>');
        try {
            $this->s3->setLegalHold('bkt', 'k', 'v', false);
            $this->fail('expected an error');
        } catch (MaxiofsError $e) {
            $this->assertSame(MaxiofsError::ACCESS_DENIED, $e->type);
            $this->assertSame('S3 PUT bkt/k: AccessDenied', $e->getMessage());
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }

    public function testNetworkErrorIsTyped(): void
    {
        $this->t->queueException(new \Maxiofs\Http\TransportException('timeout'));
        $this->expectException(MaxiofsError::class);
        $this->s3->legalHold('bkt', 'k', 'v');
    }

    private static function authFor(string $endpoint): string
    {
        $t = new FakeTransport();
        $t->queue(200, '<LegalHold><Status>OFF</Status></LegalHold>');
        (new S3Client($t, $endpoint, 'AKTEST', self::SECRET, static fn (): int => 1797000000))->legalHold('bkt', 'k', 'v');
        return (string) $t->requests[0]['headers']['Authorization'];
    }

    public function testDefaultPortIsNotSigned(): void
    {
        // curl sends "Host: s3.example" for a default port: the signature must cover the same value.
        $this->assertSame(self::authFor('https://s3.example'), self::authFor('https://s3.example:443'));
        $this->assertSame(self::authFor('http://s3.example'), self::authFor('http://s3.example:80'));
        $this->assertNotSame(self::authFor('http://s3.example'), self::authFor('http://s3.example:9080'));
        $this->assertNotSame(self::authFor('https://s3.example'), self::authFor('https://s3.example:80'));
    }
}
