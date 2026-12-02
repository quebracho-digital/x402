<?php

declare(strict_types=1);

namespace Quebracho\X402\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Quebracho\X402\A2a;
use Quebracho\X402\A2aExecutor;
use Quebracho\X402\A2aServer;
use Quebracho\X402\AddressCheck;
use Quebracho\X402\AgentCard;
use Quebracho\X402\Budget;
use Quebracho\X402\Buyer;
use Quebracho\X402\CacheTaskStore;
use Quebracho\X402\EvmExact;
use Quebracho\X402\FileLedger;
use Quebracho\X402\Networks;
use Quebracho\X402\PayingA2aClient;
use Quebracho\X402\Scheme;
use Quebracho\X402\Settlement;
use Quebracho\X402\Signer;
use Quebracho\X402\Stop;
use Quebracho\X402\X402A2aMiddleware;

/**
 * The A2A buyer against this library's A2A seller, no network: one SendMessage in, the paid task out.
 */
final class PayingA2aClientTest extends TestCase
{
    use TempClaims;

    private const string KEY = '0x4c0883a69102937d6231471b5dbb6204fe5129617082792ae468d01a3f362318';

    public int $served = 0;
    /** @var list<RequestInterface> what reached the seller */
    public array $sent = [];
    /** @var list<array{string, string, bool}> taskId, amount, success */
    private array $paid = [];
    /** @var list<array{array, string}> */
    private array $refused = [];

    private function seller(?\Closure $settle = null): ClientInterface
    {
        $f = new Psr17Factory();
        $tasks = new CacheTaskStore(new ArrayCache(), fn (): int => time());
        $req = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
        $middleware = new X402A2aMiddleware(
            schemes: [new EvmExact()],
            price: fn (array $m): ?array => isset($m['parts'][0]['data']['skill']) ? [$req] : null,
            tasks: $tasks,
            ledger: new FileLedger($this->claimsDir()),
            responses: $f,
            streams: $f,
            settle: $settle ?? Settlement::mock(),
            clock: fn (): int => time(),
        );
        $executor = new class($this) implements A2aExecutor {
            public function __construct(private PayingA2aClientTest $test)
            {
            }

            public function execute(array $message, string $taskId, string $contextId): array
            {
                ++$this->test->served;

                return ['state' => A2a::COMPLETED, 'parts' => [['text' => 'paid content']]];
            }
        };
        $server = new A2aServer($executor, $tasks, new AgentCard('S', 'Seller.', 'https://seller.example/a2a', '1.0.0', [['id' => 'check', 'name' => 'Check', 'description' => 'Checks.', 'tags' => []]]), $f, $f, clock: fn (): int => time());

        return new class($this, $middleware, $server) implements ClientInterface {
            public function __construct(private PayingA2aClientTest $test, private X402A2aMiddleware $middleware, private A2aServer $server)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->test->sent[] = $request;

                return $this->middleware->process(new ServerRequest('POST', $request->getUri(), $request->getHeaders(), (string) $request->getBody()), $this->server);
            }
        };
    }

    private function buyer(Budget $budget, ?ClientInterface $seller = null, ?EventDispatcherInterface $events = null, ?Stop $stop = null, ?array $schemes = null): PayingA2aClient
    {
        return new PayingA2aClient(
            $seller ?? $this->seller(),
            $schemes ?? [new EvmExact(new Signer(self::KEY))],
            $budget,
            new Psr17Factory(),
            onPaid: function (string $taskId, array $req, array $receipt): void {
                $this->paid[] = [$taskId, $req['amount'], $receipt['success']];
            },
            events: $events,
            onRefused: function (array $req, string $reason): void {
                $this->refused[] = [$req, $reason];
            },
            stop: $stop,
        );
    }

    private static function ask(string $version = A2a::V03, bool $priced = true): Request
    {
        $part = $priced ? ['data' => ['skill' => 'check']] : ['text' => 'hello'];
        if (A2a::V03 === $version) {
            $part = $priced ? ['kind' => 'data'] + $part : ['kind' => 'text'] + $part;
        }
        $headers = ['Content-Type' => 'application/json'] + (A2a::V10 === $version ? ['A2A-Version' => '1.0'] : []);

        return new Request('POST', 'https://seller.example/a2a', $headers, json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => A2a::V03 === $version ? 'message/send' : 'SendMessage', 'params' => ['message' => ['role' => A2a::V03 === $version ? 'user' : 'ROLE_USER', 'messageId' => 'm-1', 'parts' => [$part]]]]));
    }

    private static function task(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true)['result'];
    }

    public function testItPaysTheOfferAndReturnsThePaidTask(): void
    {
        $budget = Budget::usd('eip155:84532', '0.05');
        $task = self::task($this->buyer($budget)->sendRequest(self::ask()));
        self::assertSame('completed', $task['status']['state']);
        self::assertTrue($task['status']['message']['metadata'][A2a::RECEIPTS][0]['success']);
        self::assertSame('10000', $budget->spent('eip155:84532'));
        self::assertSame([[$task['id'], '10000', true]], $this->paid);
        self::assertSame(1, $this->served);
        self::assertCount(2, $this->sent);
    }

    public function testItWorksIn10(): void
    {
        $task = self::task($this->buyer(Budget::usd('eip155:84532', '0.05'))->sendRequest(self::ask(A2a::V10)));
        self::assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        self::assertSame('1.0', $this->sent[1]->getHeaderLine('A2A-Version'));
    }

    public function testItActivatesTheExtensionUnderBothHeaders(): void
    {
        $this->buyer(Budget::usd('eip155:84532', '0.05'))->sendRequest(self::ask());
        foreach ($this->sent as $request) {
            self::assertStringContainsString(A2a::EXTENSION_V02, $request->getHeaderLine('X-A2A-Extensions'));
            self::assertStringContainsString(A2a::EXTENSION_V02, $request->getHeaderLine('A2A-Extensions'));
        }
    }

    public function testItKeepsAnExtensionTheCallerAlreadyActivated(): void
    {
        $request = self::ask()->withHeader('A2A-Extensions', 'https://example.com/ext/geo/v1');
        $this->buyer(Budget::usd('eip155:84532', '0.05'))->sendRequest($request);
        self::assertStringContainsString('https://example.com/ext/geo/v1', $this->sent[0]->getHeaderLine('A2A-Extensions'));
        self::assertStringContainsString(A2a::EXTENSION_V02, $this->sent[0]->getHeaderLine('A2A-Extensions'));
    }

    public function testThePaymentGoesOnTheOffersTaskAndContext(): void
    {
        $this->buyer(Budget::usd('eip155:84532', '0.05'))->sendRequest(self::ask());
        $offer = json_decode((string) $this->sent[0]->getBody(), true);
        $payment = json_decode((string) $this->sent[1]->getBody(), true)['params']['message'];
        self::assertSame(A2a::PAYMENT_SUBMITTED, $payment['metadata'][A2a::STATUS]);
        self::assertSame(2, $payment['metadata'][A2a::PAYLOAD]['x402Version']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $payment['taskId']);
        self::assertArrayHasKey('contextId', $payment);
        self::assertNotSame($offer['params']['message']['messageId'], $payment['messageId']);
        self::assertSame($offer['id'], json_decode((string) $this->sent[1]->getBody(), true)['id']);
    }

    public function testFreeMessagesAndOtherMethodsPassThrough(): void
    {
        $budget = Budget::usd('eip155:84532', '0.05');
        $task = self::task($this->buyer($budget)->sendRequest(self::ask(priced: false)));
        self::assertSame('completed', $task['status']['state']);
        self::assertSame('0', $budget->spent('eip155:84532'));
        self::assertCount(1, $this->sent);
        $get = new Request('POST', 'https://seller.example/a2a', [], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tasks/get', 'params' => ['id' => 'nope']]));
        self::assertSame(A2a::TASK_NOT_FOUND, json_decode((string) $this->buyer($budget)->sendRequest($get)->getBody(), true)['error']['code']);
    }

    public function testItStopsAtTheCapAndHandsBackTheOffer(): void
    {
        $budget = Budget::usd('eip155:84532', '0.02');
        $client = $this->buyer($budget);
        $states = array_map(fn () => self::task($client->sendRequest(self::ask()))['status']['state'], range(1, 3));
        self::assertSame(['completed', 'completed', 'input-required'], $states);
        self::assertSame('20000', $budget->spent('eip155:84532'));
        self::assertSame(2, $this->served);
        self::assertNotEmpty($this->refused);
    }

    public function testItNeverPaysOnANetworkWithoutACap(): void
    {
        $task = self::task($this->buyer(Budget::usd('eip155:11155111', '1'))->sendRequest(self::ask()));
        self::assertSame('input-required', $task['status']['state']);
        self::assertSame(0, $this->served);
        self::assertCount(1, $this->sent);
    }

    public function testAFailedPaymentIsNotRetried(): void
    {
        $budget = Budget::usd('eip155:84532', '0.05');
        $task = self::task($this->buyer($budget, $this->seller(fn (array $p, array $r): array => ['success' => false, 'errorReason' => 'insufficient_funds', 'transaction' => '', 'network' => $r['network']]))->sendRequest(self::ask()));
        self::assertSame(A2a::PAYMENT_FAILED, $task['status']['message']['metadata'][A2a::STATUS]);
        // One offer, one payment: a second offer in the answer is not signed again.
        self::assertCount(2, $this->sent);
        // Signed is committed: the seller holds an authorization it could settle.
        self::assertSame('10000', $budget->spent('eip155:84532'));
        self::assertSame([], array_filter($this->paid, fn (array $p): bool => $p[2]));
    }

    public function testTheBuyerNeverSignsForADeniedPayTo(): void
    {
        $denying = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                if ($event instanceof AddressCheck && AddressCheck::PAY_TO === $event->role) {
                    $event->reject('address_denied');
                }

                return $event;
            }
        };
        $budget = Budget::usd('eip155:84532', '0.05');
        $task = self::task($this->buyer($budget, events: $denying)->sendRequest(self::ask()));
        self::assertSame('input-required', $task['status']['state']);
        self::assertSame('0', $budget->spent('eip155:84532'));
        self::assertSame('address_denied', $this->refused[0][1]);
        self::assertCount(1, $this->sent);
    }

    public function testAStoppedBuyerSignsNothing(): void
    {
        $file = sys_get_temp_dir().'/x402-stop-'.bin2hex(random_bytes(4));
        touch($file);
        try {
            $budget = Budget::usd('eip155:84532', '0.05');
            $task = self::task($this->buyer($budget, stop: new Stop($file))->sendRequest(self::ask()));
        } finally {
            unlink($file);
        }
        self::assertSame('input-required', $task['status']['state']);
        self::assertSame('0', $budget->spent('eip155:84532'));
        self::assertSame(Stop::REASON, $this->refused[0][1]);
    }

    public function testAPayThatThrowsSpendsNothing(): void
    {
        $failing = new class implements Scheme {
            public function supports(string $network): bool
            {
                return true;
            }

            public function pay(array $required, array $req): array
            {
                throw new \RuntimeException('no key');
            }

            public function verify(array $payment, array $req): ?string
            {
                return null;
            }

            public function payer(array $payment): ?string
            {
                return null;
            }
        };
        $budget = Budget::usd('eip155:84532', '0.05');
        try {
            $this->buyer($budget, schemes: [$failing])->sendRequest(self::ask());
            self::fail('the pay error must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertSame('no key', $e->getMessage());
        }
        self::assertSame('0', $budget->spent('eip155:84532'));
        self::assertSame(0, $this->served);
    }

    /** A seller that answers with whatever offer the test wrote. */
    private function fake(array $result): ClientInterface
    {
        return new class($this, $result) implements ClientInterface {
            public function __construct(private PayingA2aClientTest $test, private array $result)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->test->sent[] = $request;

                return new Response(200, ['Content-Type' => 'application/json'], json_encode(['jsonrpc' => '2.0', 'id' => 7, 'result' => $this->result]));
            }
        };
    }

    private static function offer(array $required, array $task = []): array
    {
        return $task + ['kind' => 'task', 'id' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479', 'contextId' => 'c', 'status' => ['state' => 'input-required', 'message' => ['kind' => 'message', 'role' => 'agent', 'messageId' => 'a', 'parts' => [['kind' => 'text', 'text' => 'pay']], 'metadata' => [A2a::STATUS => A2a::PAYMENT_REQUIRED, A2a::REQUIRED => $required]]]];
    }

    public function testAnX402V1OfferIsNotPaid(): void
    {
        $req = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
        $budget = Budget::usd('eip155:84532', '0.05');
        $this->buyer($budget, $this->fake(self::offer(['x402Version' => 1, 'accepts' => [$req]])))->sendRequest(self::ask());
        self::assertCount(1, $this->sent);
        self::assertSame('0', $budget->spent('eip155:84532'));
    }

    public function testAnOfferNotInInputRequiredIsNotPaid(): void
    {
        $req = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
        $offer = self::offer(['x402Version' => 2, 'accepts' => [$req]]);
        $offer['status']['state'] = 'completed';
        $budget = Budget::usd('eip155:84532', '0.05');
        $this->buyer($budget, $this->fake($offer))->sendRequest(self::ask());
        self::assertCount(1, $this->sent);
        self::assertSame('0', $budget->spent('eip155:84532'));
    }

    public function testAnOfferWithABadTaskIdIsNotPaid(): void
    {
        $req = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
        $budget = Budget::usd('eip155:84532', '0.05');
        $this->buyer($budget, $this->fake(self::offer(['x402Version' => 2, 'accepts' => [$req]], ['id' => "../x\n"])))->sendRequest(self::ask());
        self::assertCount(1, $this->sent);
        self::assertSame('0', $budget->spent('eip155:84532'));
    }

    public function testAnEmbeddedFlowOfferIsNotPaid(): void
    {
        // payment-required without x402.payment.required: AP2's embedded flow, not supported.
        $offer = self::offer([]);
        unset($offer['status']['message']['metadata'][A2a::REQUIRED]);
        $budget = Budget::usd('eip155:84532', '0.05');
        $this->buyer($budget, $this->fake($offer))->sendRequest(self::ask());
        self::assertCount(1, $this->sent);
        self::assertSame('0', $budget->spent('eip155:84532'));
    }

    // --- Second audit 2026-11-27 (x402-reviewer) --------------------------------------------------------------

    public function testThePaidMessageCarriesNoStaleContentLength(): void
    {
        $request = self::ask();
        $request = $request->withHeader('Content-Length', (string) $request->getBody()->getSize());
        $this->buyer(Budget::usd('eip155:84532', '0.05'))->sendRequest($request);
        $paid = $this->sent[1];
        $length = $paid->getHeaderLine('Content-Length');
        self::assertTrue('' === $length || (int) $length === \strlen((string) $paid->getBody()), "Content-Length $length");
    }

    public function testAnOfferWithoutAPaymentStatusIsReturnedQuietly(): void
    {
        $offer = self::offer([]);
        $offer['status']['message']['metadata'] = ['other' => 1];
        $budget = Budget::usd('eip155:84532', '0.05');
        $raised = null;
        set_error_handler(function (int $no, string $text) use (&$raised): bool {
            $raised = $text;

            return true;
        });
        try {
            $this->buyer($budget, $this->fake($offer))->sendRequest(self::ask());
            unset($offer['status']['message']['metadata']);
            $this->buyer($budget, $this->fake($offer))->sendRequest(self::ask());
        } finally {
            restore_error_handler();
        }
        self::assertNull($raised);
        self::assertSame('0', $budget->spent('eip155:84532'));
    }

    public function testTheBuyerBuildsOne(): void
    {
        $client = Buyer::with([new EvmExact(new Signer(self::KEY))], Budget::usd('eip155:84532', '0.05'))->a2a($this->seller(), new Psr17Factory());
        self::assertInstanceOf(PayingA2aClient::class, $client);
        self::assertSame('completed', self::task($client->sendRequest(self::ask()))['status']['state']);
    }
}
