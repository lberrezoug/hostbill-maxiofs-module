<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\ConsoleClient;
use Maxiofs\Http\CurlTransport;
use Maxiofs\Http\TransportException;
use Maxiofs\MaxiofsError;
use Maxiofs\NullLogger;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

final class ConsoleClientTest extends TestCase
{
    private FakeTransport $t;
    /** @var list<int> */
    private array $slept = [];

    private function client(int $retries = 3): ConsoleClient
    {
        return new ConsoleClient($this->t, 'https://c.example/', 'svc', 'pw', new NullLogger(), $retries,
            function (int $s): void { $this->slept[] = $s; });
    }

    protected function setUp(): void
    {
        $this->t = new FakeTransport();
        $this->slept = [];
    }

    private function queueLogin(): void
    {
        $this->t->queue(200, ['success' => true, 'access_token' => 'A1', 'refresh_token' => 'R1', 'expires_in' => 900]);
    }

    public function testLoginThenBearerAndUnwrap(): void
    {
        $this->queueLogin();
        $this->t->queue(200, ['success' => true, 'data' => ['id' => 'svc']]);
        $me = $this->client()->request('GET', '/auth/me');
        self::assertSame(['id' => 'svc'], $me);
        self::assertSame('https://c.example/api/v1/auth/login', $this->t->requests[0]['url']);
        self::assertSame(['username' => 'svc', 'password' => 'pw'], $this->t->requests[0]['body']);
        self::assertSame('Bearer A1', $this->t->requests[1]['headers']['Authorization']);
    }

    public function testDoubleEnvelopeIsUnwrapped(): void
    {
        $this->queueLogin();
        $this->t->queue(200, ['success' => true, 'data' => ['success' => true, 'data' => [['id' => 't1']]]]);
        self::assertSame([['id' => 't1']], $this->client()->request('GET', '/tenants'));
    }

    public function testNullDataBecomesEmptyArray(): void
    {
        $this->queueLogin();
        $this->t->queue(200, ['success' => true, 'data' => ['success' => true, 'data' => null]]);
        self::assertSame([], $this->client()->request('GET', '/tenants'));
    }

    public function testTwoFactorIsRefusedClearly(): void
    {
        $this->t->queue(200, ['success' => true, 'requires_2fa' => true, 'two_factor_token' => 'x']);
        $this->expectException(MaxiofsError::class);
        $this->expectExceptionMessage('2FA');
        $this->client()->login();
    }

    public function testRetriesOn503WithRetryAfter(): void
    {
        $this->queueLogin();
        $this->t->queue(503, ['success' => false, 'error' => 'electing'], ['Retry-After' => '5']);
        $this->t->queue(200, ['success' => true, 'data' => ['ok' => 1]]);
        self::assertSame(['ok' => 1], $this->client()->request('PUT', '/tenants/t1', ['maxBuckets' => 2]));
        self::assertSame([5], $this->slept);
    }

    public function testGivesUpAfterMaxRetries(): void
    {
        $this->queueLogin();
        for ($i = 0; $i < 3; $i++) {
            $this->t->queue(503, ['success' => false, 'error' => 'down'], ['Retry-After' => '1']);
        }
        try {
            $this->client(2)->request('GET', '/tenants');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::UNAVAILABLE, $e->type);
        }
    }

    public function testReloginOnceOn401(): void
    {
        $this->queueLogin();
        $this->t->queue(401, ['success' => false, 'error' => 'expired']);
        $this->t->queue(200, ['success' => true, 'access_token' => 'A2', 'refresh_token' => 'R2', 'expires_in' => 900]);
        $this->t->queue(200, ['success' => true, 'data' => ['ok' => 1]]);
        self::assertSame(['ok' => 1], $this->client()->request('GET', '/auth/me'));
        self::assertSame('Bearer A2', $this->t->requests[3]['headers']['Authorization']);
    }

    public function testQuotaErrorIsTyped(): void
    {
        $this->queueLogin();
        $this->t->queue(403, ['success' => false, 'error' => 'Tenant access keys quota exceeded (2/2). Cannot create more access keys.']);
        try {
            $this->client()->request('POST', '/users/u/access-keys');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::QUOTA, $e->type);
            self::assertStringContainsString('quota', strtolower($e->userMessage()));
        }
    }

    public function testTransportErrorOnPostIsNotRetried(): void
    {
        $this->queueLogin();
        $this->t->queueException(new TransportException('read timeout'));
        try {
            $this->client()->request('POST', '/tenants', ['name' => 't1']);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::NETWORK, $e->type);
            self::assertStringContainsString('may have applied', $e->getMessage());
        }
        self::assertCount(2, $this->t->requests, 'login + a single POST attempt');
        self::assertSame([], $this->slept);
    }

    public function testTransportErrorOnGetIsRetried(): void
    {
        $this->queueLogin();
        $this->t->queueException(new TransportException('connection reset'));
        $this->t->queue(200, ['success' => true, 'data' => ['ok' => 1]]);
        self::assertSame(['ok' => 1], $this->client()->request('GET', '/tenants'));
        self::assertCount(3, $this->t->requests, 'login + failed GET + retried GET');
        self::assertSame([2], $this->slept);
    }

    public function testErrorMessagesNeverContainSecrets(): void
    {
        $this->t->queue(401, ['success' => false, 'error' => 'Invalid credentials']);
        try {
            $this->client()->login();
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::AUTH, $e->type);
            self::assertStringNotContainsString('pw', $e->getMessage());
        }
    }
    public function testNonJsonBodyIsRefusedAsUnreadable(): void
    {
        $this->queueLogin();
        $this->t->queue(200, '<html>proxy</html>');
        try {
            $this->client()->request('GET', '/tenants');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::INVALID, $e->type);
            self::assertStringContainsString('unreadable MaxIOFS response', $e->getMessage());
        }
    }

    public function testJsonScalarBodyIsRefusedAsUnreadable(): void
    {
        $this->queueLogin();
        $this->t->queue(200, '"ok"');
        $this->expectException(MaxiofsError::class);
        $this->expectExceptionMessage('unreadable MaxIOFS response');
        $this->client()->request('GET', '/tenants');
    }

    public function testEmptyBodyIsAnEmptyResult(): void
    {
        $this->queueLogin();
        $this->t->queue(204, '');
        self::assertSame([], $this->client()->request('DELETE', '/x'));
    }

    public function testNetworkErrorKeepsTransportExceptionAsPrevious(): void
    {
        $this->queueLogin();
        $cause = new TransportException('connection reset');
        $this->t->queueException($cause);
        try {
            $this->client(0)->request('GET', '/tenants');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::NETWORK, $e->type);
            self::assertSame($cause, $e->getPrevious());
        }
    }

    public function testOnlyTransportExceptionIsTreatedAsNetworkError(): void
    {
        $this->queueLogin();
        $this->t->queueException(new \RuntimeException('bogue interne'));
        try {
            $this->client()->request('GET', '/tenants');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::fail('an internal error must not become a network error');
        } catch (\RuntimeException $e) {
            self::assertSame('bogue interne', $e->getMessage());
        }
        self::assertSame([], $this->slept);
    }

    public function testCurlTransportThrowsTransportExceptionWhenUnreachable(): void
    {
        $this->expectException(TransportException::class);
        (new CurlTransport(2, true))->send('GET', 'http://127.0.0.1:1/', [], null);
    }

    public function testCurlTransportRefusesNonHttpProtocols(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'maxiofs-proto');
        file_put_contents($f, 'contenu local');
        try {
            foreach (['file://' . $f, 'dict://127.0.0.1:1/x', 'gopher://127.0.0.1:1/x'] as $url) {
                try {
                    (new CurlTransport(2, true))->send('GET', $url, [], null);
                    self::fail("protocol accepted: $url");
                } catch (TransportException $e) {
                    self::assertStringContainsString('Network error to MaxIOFS', $e->getMessage());
                }
            }
        } finally {
            unlink($f);
        }
    }

    /** @return iterable<string,array{class-string,string,string}> */
    public static function sensitiveParameters(): iterable
    {
        yield 'ConsoleClient::__construct password' => [ConsoleClient::class, '__construct', 'password'];
        yield 'ConsoleClient::request body' => [ConsoleClient::class, 'request', 'body'];
        yield 'ConsoleClient::requestRaw body' => [ConsoleClient::class, 'requestRaw', 'body'];
        yield 'ConsoleClient::send body' => [ConsoleClient::class, 'send', 'body'];
        yield 'HttpTransport::send body' => [\Maxiofs\Http\HttpTransport::class, 'send', 'body'];
        yield 'CurlTransport::send body' => [CurlTransport::class, 'send', 'body'];
        yield 'CurlTransport::exec body' => [CurlTransport::class, 'exec', 'body'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sensitiveParameters')]
    public function testPayloadParametersAreSensitive(string $class, string $method, string $param): void
    {
        foreach ((new \ReflectionMethod($class, $method))->getParameters() as $p) {
            if ($p->getName() === $param) {
                self::assertCount(1, $p->getAttributes(\SensitiveParameter::class), "$class::$method \$$param");
                return;
            }
        }
        self::fail("parameter $param missing from $class::$method");
    }

    public function testLoginExposesMustChangePassword(): void
    {
        $this->t->queue(200, ['access_token' => 'A1', 'must_change_password' => true]);
        $c = $this->client();
        self::assertFalse($c->mustChangePassword());
        $c->login();
        self::assertTrue($c->mustChangePassword());
    }

    public function testSqliteBusyIsRetriedWithBackoffForAnyMethod(): void
    {
        $this->queueLogin();
        $this->t->queue(500, ['success' => false, 'error' => 'failed to update user: database is locked (5) (SQLITE_BUSY)']);
        $this->t->queue(500, ['success' => false, 'error' => 'Database Is Locked']);
        $this->t->queue(200, ['success' => true, 'data' => ['ok' => 1]]);
        self::assertSame(['ok' => 1], $this->client()->request('POST', '/users', ['username' => 'u']));
        self::assertCount(4, $this->t->requests, 'login + 2 refusals + success');
        self::assertSame([1, 2], $this->slept);
    }

    public function testSqliteBusyGivesUpAfterFourRetriesWithUnavailable(): void
    {
        $this->queueLogin();
        for ($i = 0; $i < 5; $i++) {
            $this->t->queue(500, ['success' => false, 'error' => 'failed to update user: SQLITE_BUSY']);
        }
        try {
            $this->client()->request('PUT', '/users/hb-1-ops', ['status' => 'inactive']);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::UNAVAILABLE, $e->type);
        }
        self::assertSame([1, 2, 4, 8], $this->slept);
        self::assertSame(0, $this->t->remaining());
    }

    public function testOtherServerErrorIsNotRetried(): void
    {
        $this->queueLogin();
        $this->t->queue(500, ['success' => false, 'error' => 'failed to update user: disk full']);
        try {
            $this->client()->request('PUT', '/users/u', ['status' => 'active']);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::UNAVAILABLE, $e->type);
        }
        self::assertCount(2, $this->t->requests);
        self::assertSame([], $this->slept);
    }
}
