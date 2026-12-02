<?php

declare(strict_types=1);

namespace Quebracho\X402\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Quebracho\X402\EvmExact;
use Quebracho\X402\FileLedger;
use Quebracho\X402\Networks;
use Quebracho\X402\PaymentHeaders;
use Quebracho\X402\Sale;
use Quebracho\X402\Settlement;
use Quebracho\X402\Signer;
use Quebracho\X402\X402McpMiddleware;
use Quebracho\X402\X402Middleware;

/**
 * What a replayed answer may carry, and what it may be replayed for (ROADMAP: "A replayed answer carries only an
 * allowlist of headers" and "Bind a stored state to the method and resource too").
 */
final class ReplaySafetyTest extends TestCase
{
    use TempClaims;

    private const string BUYER = '0x4c0883a69102937d6231471b5dbb6204fe5129617082792ae468d01a3f362318';

    private int $runs = 0;
    private FileLedger $ledger;

    protected function setUp(): void
    {
        $this->ledger = new FileLedger($this->claimsDir());
    }

    private function http(): X402Middleware
    {
        $req = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
        $f = new Psr17Factory();

        // One offer for every route: what a stored state is bound to must be the route, not only the offer.
        return new X402Middleware([new EvmExact()], static fn (ServerRequestInterface $r) => [$req], static fn (string $k): bool => throw new \LogicException('ledger claims'), $f, $f, Settlement::mock(), ledger: $this->ledger);
    }

    private function mcp(): X402McpMiddleware
    {
        $req = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
        $f = new Psr17Factory();

        return new X402McpMiddleware([new EvmExact()], static fn (array $p) => [$req], static fn (string $k): bool => throw new \LogicException('ledger claims'), $f, $f, Settlement::mock(), ledger: $this->ledger);
    }

    /** @param array<string, string|string[]> $headers */
    private function handler(array $headers = [], int $status = 200, string $body = 'paid content'): RequestHandlerInterface
    {
        return new class($this->runs, new Response($status, $headers, $body)) implements RequestHandlerInterface {
            public function __construct(private int &$runs, private ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ++$this->runs;

                return $this->response;
            }
        };
    }

    private function payment(X402Middleware $middleware, string $method = 'POST', string $path = '/paid'): array
    {
        $first = $middleware->process(new ServerRequest($method, 'https://example.test'.$path), $this->handler());
        $required = PaymentHeaders::decode($first->getHeaderLine(PaymentHeaders::REQUIRED));

        return (new EvmExact(new Signer(self::BUYER)))->pay($required, $required['accepts'][0]);
    }

    private static function paid(array $payment, string $method = 'POST', string $path = '/paid'): ServerRequest
    {
        return new ServerRequest($method, 'https://example.test'.$path, [PaymentHeaders::SIGNATURE => PaymentHeaders::encode($payment)]);
    }

    // --- Headers of a replayed answer -------------------------------------------------------------------------

    public function testAReplayCarriesOnlyTheAllowedHeaders(): void
    {
        $mw = $this->http();
        $payment = $this->payment($mw);
        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="report.pdf"',
            'Content-Language' => 'es',
            'Set-Cookie' => 'session=first-buyer; HttpOnly',
            'Authorization' => 'Bearer leaked',
            'WWW-Authenticate' => 'Basic realm="x"',
            'X-Internal-User' => '42',
        ];
        $first = $mw->process(self::paid($payment), $this->handler($headers));
        // The first delivery is the handler's own answer: the allowlist is for what is stored and replayed.
        self::assertSame('session=first-buyer; HttpOnly', $first->getHeaderLine('Set-Cookie'));

        $again = $mw->process(self::paid($payment), $this->handler($headers));
        self::assertSame(1, $this->runs);
        self::assertSame('paid content', (string) $again->getBody());
        self::assertSame('application/pdf', $again->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="report.pdf"', $again->getHeaderLine('Content-Disposition'));
        self::assertSame('es', $again->getHeaderLine('Content-Language'));
        foreach (['Set-Cookie', 'Authorization', 'WWW-Authenticate', 'X-Internal-User'] as $name) {
            self::assertFalse($again->hasHeader($name), $name);
        }
        self::assertTrue(PaymentHeaders::decode($again->getHeaderLine(PaymentHeaders::RESPONSE))['success']);
    }

    public function testTheStoredStateHoldsNoDisallowedHeader(): void
    {
        $mw = $this->http();
        $payment = $this->payment($mw);
        $mw->process(self::paid($payment), $this->handler(['Set-Cookie' => 'session=secret', 'Content-Type' => 'text/plain']));
        $stored = $this->ledger->get(Settlement::key($payment, [new EvmExact()]));
        self::assertNotNull($stored);
        $text = json_encode($stored);
        self::assertStringNotContainsString('session=secret', $text);
        self::assertStringNotContainsStringIgnoringCase('set-cookie', $text);
    }

    public function testTheAllowlistIsDeclaredAsASet(): void
    {
        self::assertSame(['Content-Type', 'Content-Language', 'Content-Disposition', 'Content-Location', 'Cache-Control', 'Last-Modified', 'ETag', 'Link'], Sale::REPLAY_HEADERS);
    }

    public function testRestoreFiltersAStateWrittenBeforeTheAllowlist(): void
    {
        // A state stored by an older version (every header kept) is cleaned when it is replayed.
        $f = new Psr17Factory();
        $response = Settlement::restore(['status' => 200, 'headers' => ['Set-Cookie' => 'a=b', 'Content-Type' => 'text/plain', 'authorization' => 'x'], 'body' => base64_encode('ok')], $f, $f);
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertFalse($response->hasHeader('Authorization'));
        self::assertSame('ok', (string) $response->getBody());
    }

    public function testRestoreMatchesHeaderNamesWhateverTheirCase(): void
    {
        $f = new Psr17Factory();
        $response = Settlement::restore(['status' => 200, 'headers' => ['content-type' => 'text/plain', 'SET-COOKIE' => 'a=b'], 'body' => base64_encode('ok')], $f, $f);
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    #[DataProvider('unstorable')]
    public function testAnAnswerThatCannotBeReplayedFaithfullyIsNotStored(array $headers, int $status): void
    {
        $mw = $this->http();
        $payment = $this->payment($mw);
        self::assertSame($status, $mw->process(self::paid($payment), $this->handler($headers, $status))->getStatusCode());
        $again = $mw->process(self::paid($payment), $this->handler($headers, $status));
        // Not stored: a retry is refused as already settled, never served a body that differs from the first.
        self::assertSame(1, $this->runs);
        self::assertSame(409, $again->getStatusCode());
        self::assertSame('already_settled', json_decode((string) $again->getBody(), true)['error']);
        self::assertNotSame('paid content', (string) $again->getBody());
    }

    public static function unstorable(): iterable
    {
        yield 'compressed' => [['Content-Encoding' => 'gzip'], 200];
        yield 'varies by request' => [['Vary' => 'Accept-Language'], 200];
        yield 'a range' => [['Content-Range' => 'bytes 0-9/100'], 206];
    }

    public function testVaryOnlyOnAcceptEncodingIsStillStoredWhenNotCompressed(): void
    {
        // Vary: Accept-Encoding on an uncompressed body is the common default of servers; the body is the same.
        $mw = $this->http();
        $payment = $this->payment($mw);
        $mw->process(self::paid($payment), $this->handler(['Vary' => 'Accept-Encoding']));
        self::assertSame('paid content', (string) $mw->process(self::paid($payment), $this->handler())->getBody());
        self::assertSame(1, $this->runs);
    }

    // --- What a stored state is bound to -------------------------------------------------------------------

    public function testAPaymentForOneRouteIsNotReplayedOnAnotherWithTheSameOffer(): void
    {
        $mw = $this->http();
        $payment = $this->payment($mw, path: '/cheap');
        self::assertSame(200, $mw->process(self::paid($payment, path: '/cheap'), $this->handler(body: 'cheap content'))->getStatusCode());
        $other = $mw->process(self::paid($payment, path: '/premium'), $this->handler(body: 'premium content'));
        self::assertSame(409, $other->getStatusCode());
        self::assertSame('already_settled', json_decode((string) $other->getBody(), true)['error']);
        self::assertStringNotContainsString('content', (string) $other->getBody());
        self::assertSame(1, $this->runs);
    }

    public function testAPaymentForOneMethodIsNotReplayedOnAnother(): void
    {
        $mw = $this->http();
        $payment = $this->payment($mw, 'GET');
        $mw->process(self::paid($payment, 'GET'), $this->handler());
        self::assertSame(409, $mw->process(self::paid($payment, 'DELETE'), $this->handler())->getStatusCode());
        self::assertSame(1, $this->runs);
    }

    public function testTheQueryIsPartOfTheRoute(): void
    {
        $mw = $this->http();
        $payment = $this->payment($mw, path: '/report?id=1');
        $mw->process(self::paid($payment, path: '/report?id=1'), $this->handler());
        self::assertSame(409, $mw->process(self::paid($payment, path: '/report?id=2'), $this->handler())->getStatusCode());
        self::assertSame('paid content', (string) $mw->process(self::paid($payment, path: '/report?id=1'), $this->handler())->getBody());
        self::assertSame(1, $this->runs);
    }

    public function testAnMcpPaymentForOneToolIsNotReplayedOnAnother(): void
    {
        $mw = $this->mcp();
        $call = static fn (string $tool, ?array $payment = null): ServerRequest => new ServerRequest('POST', 'https://example.test/mcp', ['Content-Type' => 'application/json'], json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => []] + (null === $payment ? [] : ['_meta' => [X402McpMiddleware::PAYMENT => $payment]])]));
        $tool = fn (): RequestHandlerInterface => $this->handler(['Content-Type' => 'application/json'], body: json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['content' => [['type' => 'text', 'text' => 'tool output']]]]));
        $required = json_decode((string) $mw->process($call('cheap'), $tool())->getBody(), true)['result']['structuredContent'];
        $payment = (new EvmExact(new Signer(self::BUYER)))->pay($required, $required['accepts'][0]);
        $mw->process($call('cheap', $payment), $tool());
        $other = json_decode((string) $mw->process($call('premium', $payment), $tool())->getBody(), true)['result'];
        self::assertTrue($other['isError']);
        self::assertSame('already_settled', $other['structuredContent']['error']);
        self::assertSame(1, $this->runs);
    }

    public function testTheFingerprintTakesTheResource(): void
    {
        $req = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
        self::assertNotSame(Sale::purchaseFingerprint($req, 'POST /a'), Sale::purchaseFingerprint($req, 'POST /b'));
        self::assertSame(Sale::purchaseFingerprint($req, 'POST /a'), Sale::purchaseFingerprint($req, 'POST /a'));
        // The one-argument call keeps its meaning (CompatibilityTest).
        self::assertSame(Sale::purchaseFingerprint($req), Sale::purchaseFingerprint($req, ''));
    }

    // --- Audit 2026-11-27 (x402-reviewer) ---------------------------------------------------------------------

    public function testAStateWrittenBeforeTheUpgradeIsStillDelivered(): void
    {
        // Medium: paid upfront by the old version, not delivered yet; the upgrade must not strand that money.
        $req = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
        $req['extra']['paymentFlow'] = 'upfront';
        $f = new Psr17Factory();
        $mw = new X402Middleware([new EvmExact()], static fn (ServerRequestInterface $r) => [$req], static fn (string $k): bool => throw new \LogicException('ledger claims'), $f, $f, static fn (): array => throw new \LogicException('no second settle'), ledger: $this->ledger);
        $required = PaymentHeaders::decode($mw->process(new ServerRequest('POST', 'https://example.test/paid'), $this->handler())->getHeaderLine(PaymentHeaders::REQUIRED));
        $payment = (new EvmExact(new Signer(self::BUYER)))->pay($required, $required['accepts'][0]);
        $receipt = ['success' => true, 'transaction' => '0xabc', 'network' => 'eip155:84532'];
        // As the previous release wrote it: an offer-only fingerprint, no binding marker.
        $this->ledger->put(Settlement::key($payment), ['status' => 'settled', 'receipt' => $receipt, 'handler_ran' => false, 'purchase' => Sale::purchaseFingerprint($req)], 600);
        $this->runs = 0;
        $response = $mw->process(self::paid($payment), $this->handler());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('paid content', (string) $response->getBody());
        self::assertSame(1, $this->runs);
    }

    public function testAPaymentForOneHostIsNotReplayedOnAnother(): void
    {
        // Low: two sites sharing one ledger, same path and offer.
        $mw = $this->http();
        $payment = $this->payment($mw);
        $mw->process(self::paid($payment), $this->handler());
        $other = new ServerRequest('POST', 'https://other.test/paid', [PaymentHeaders::SIGNATURE => PaymentHeaders::encode($payment)]);
        self::assertSame(409, $mw->process($other, $this->handler())->getStatusCode());
        self::assertSame(1, $this->runs);
    }

    public function testAnUpfrontChargeIsDeliveredOnARetryAfterItsSignatureExpired(): void
    {
        // Paid upfront, the handler failed; the buyer retries after validBefore. The money moved: deliver it.
        $now = time();
        $req = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
        $req['extra']['paymentFlow'] = 'upfront';
        $f = new Psr17Factory();
        $settles = 0;
        $settle = function (array $payment, array $r) use (&$settles): array {
            ++$settles;

            return Settlement::mock()($payment, $r);
        };
        $ledger = new ClockedLedger(function () use (&$now): int {
            return $now;
        });
        $mw = new X402Middleware([new EvmExact(null, function () use (&$now): int {
            return $now;
        })], static fn (ServerRequestInterface $r) => [$req], static fn (string $k): bool => throw new \LogicException('ledger claims'), $f, $f, $settle, ledger: $ledger);
        $required = PaymentHeaders::decode($mw->process(new ServerRequest('POST', 'https://example.test/paid'), $this->handler())->getHeaderLine(PaymentHeaders::REQUIRED));
        $payment = (new EvmExact(new Signer(self::BUYER), function () use (&$now): int {
            return $now;
        }))->pay($required, $required['accepts'][0]);
        self::assertSame(500, $mw->process(self::paid($payment), $this->handler(status: 500))->getStatusCode());
        self::assertSame(1, $settles);

        $now += 700;
        // A forged payload on the same payer and nonce (so the same ledger key) gets nothing once it expired.
        $forged = $payment;
        $forged['payload']['signature'] = '0x'.str_repeat('1', 130);
        $refused = $mw->process(self::paid($forged), $this->handler(body: 'forged run'));
        self::assertSame(402, $refused->getStatusCode());
        self::assertStringNotContainsString('forged run', (string) $refused->getBody());

        $retry = $mw->process(self::paid($payment), $this->handler());
        self::assertSame(200, $retry->getStatusCode(), (string) $retry->getBody());
        self::assertSame('paid content', (string) $retry->getBody());
        self::assertSame(1, $settles);
    }

    public function testALateRunKeepsItsChargeRecordWhileTheHandlerRuns(): void
    {
        // Final audit: the late run wrote 'handling' with the expired signature's TTL (1 s); a slow handler or a crash
        // lost the only record of the charge. The ledger runs on a clock 700 s behind until the late retry.
        $off = -700;
        $clock = function () use (&$off): int {
            return time() + $off;
        };
        $req = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
        $req['extra']['paymentFlow'] = 'upfront';
        $f = new Psr17Factory();
        $settles = 0;
        $settle = function (array $p, array $r) use (&$settles): array {
            ++$settles;

            return Settlement::mock()($p, $r);
        };
        $ledger = new ClockedLedger($clock);
        $mw = new X402Middleware([new EvmExact(null, $clock)], static fn (ServerRequestInterface $r) => [$req], static fn (string $k): bool => throw new \LogicException('ledger claims'), $f, $f, $settle, ledger: $ledger);
        $handler = static fn (int $status, ?\Closure $inside = null): RequestHandlerInterface => new class($status, $inside) implements RequestHandlerInterface {
            public function __construct(private int $status, private ?\Closure $inside)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if (null !== $this->inside) {
                    ($this->inside)();
                }

                return new Response($this->status, [], 'paid content');
            }
        };
        $required = PaymentHeaders::decode($mw->process(new ServerRequest('POST', 'https://example.test/paid'), $handler(200))->getHeaderLine(PaymentHeaders::REQUIRED));
        $payment = (new EvmExact(new Signer(self::BUYER), $clock))->pay($required, $required['accepts'][0]);
        $paid = self::paid($payment);
        self::assertSame(500, $mw->process($paid, $handler(500))->getStatusCode());
        $key = Settlement::key($payment, [new EvmExact()]);

        $off = 0;
        $during = null;
        $concurrent = null;
        $slow = function () use (&$off, $ledger, $key, &$during, &$concurrent, $mw, $paid, $handler): void {
            $off += 30;
            $during = $ledger->get($key);
            $concurrent = $mw->process($paid, $handler(200))->getStatusCode();
        };
        self::assertSame(200, $mw->process($paid, $handler(200, $slow))->getStatusCode());
        self::assertNotNull($during, 'the charge record survives a slow late handler');
        self::assertSame(409, $concurrent, 'a concurrent retry waits (in_progress), it is not told to pay');
        self::assertSame(1, $settles);
        self::assertNotNull($ledger->get($key), 'and the delivered answer stays for a replay');
    }
}
