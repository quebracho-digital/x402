<?php

declare(strict_types=1);

namespace Quebracho\X402\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Quebracho\X402\A2a;
use Quebracho\X402\A2aExecutor;
use Quebracho\X402\A2aServer;
use Quebracho\X402\AgentCard;
use Quebracho\X402\CacheTaskStore;
use Quebracho\X402\EvmExact;
use Quebracho\X402\Networks;
use Quebracho\X402\Settlement;
use Quebracho\X402\Signer;
use Quebracho\X402\Stop;
use Quebracho\X402\X402A2aMiddleware;

/**
 * Charges for A2A messages with the x402 extension (a2a-x402 spec v0.2, standalone flow), on A2A 0.3 and 1.0.
 *
 * 1. A priced message gets a task in input-required with x402.payment.required; nothing runs.
 * 2. The buyer answers on that task with x402.payment.payload; the seller checks it against what it offered
 *    for that task (never the buyer's copy), runs the buyer's original request, settles, and puts the receipt
 *    in x402.payment.receipts of a completed task.
 */
final class X402A2aMiddlewareTest extends TestCase
{
    use TempClaims;

    private const string BUYER_KEY = '0x4c0883a69102937d6231471b5dbb6204fe5129617082792ae468d01a3f362318';
    private const string BUYER = '0x2c7536E3605D9C16a7a3D7b1898e529396a65c23';

    private int $now;
    private int $settles = 0;
    private \Quebracho\X402\A2aTaskStore $tasks;
    private \Quebracho\X402\PaymentLedger $ledger;
    /** @var list<array{message: array, taskId: string}> */
    private array $runs = [];
    private \Closure $answer;
    private ?array $offer;

    protected function setUp(): void
    {
        $this->now = time();
        $this->tasks = new CacheTaskStore(new ArrayCache(), fn (): int => $this->now);
        $this->ledger = new ClockedLedger(fn (): int => $this->now);
        $this->answer = fn (): array => ['state' => A2a::COMPLETED, 'parts' => [['text' => 'clean']], 'artifacts' => [['artifactId' => 'report', 'parts' => [['data' => ['sanctioned' => false]]]]]];
        $this->offer = Networks::requirements('eip155:84532', '0.01', '0x000000000000000000000000000000000000dEaD');
    }

    /** @param array<string, mixed> $hooks named arguments of the middleware */
    private function middleware(?\Closure $settle = null, array $hooks = []): X402A2aMiddleware
    {
        $f = new Psr17Factory();
        $settle ??= Settlement::mock();
        $counted = function (array $payment, array $req) use ($settle): array {
            ++$this->settles;

            return $settle($payment, $req);
        };
        // Priced: a data part asking for the sellercheck skill. Anything else is free.
        $price = fn (array $message): ?array => ($message['parts'][0]['data']['skill'] ?? null) === 'sellercheck' && null !== $this->offer ? [$this->offer] : null;

        return new X402A2aMiddleware(...$hooks + [
            'schemes' => [new EvmExact(null, fn (): int => $this->now)],
            'price' => $price,
            'tasks' => $this->tasks,
            'ledger' => $this->ledger,
            'responses' => $f,
            'streams' => $f,
            'settle' => $counted,
            'clock' => fn (): int => $this->now,
        ]);
    }

    private function server(): A2aServer
    {
        $f = new Psr17Factory();
        $executor = new class($this->runs, $this->answer) implements A2aExecutor {
            public function __construct(private array &$runs, private \Closure &$answer)
            {
            }

            public function execute(array $message, string $taskId, string $contextId): array
            {
                $this->runs[] = ['message' => $message, 'taskId' => $taskId];

                return ($this->answer)();
            }
        };

        return new A2aServer($executor, $this->tasks, new AgentCard('Ombú', 'Market.', 'https://ombu.example/a2a', '1.0.0', [['id' => 'sellercheck', 'name' => 'Seller check', 'description' => 'Checks.', 'tags' => []]]), $f, $f, clock: fn (): int => $this->now);
    }

    /** A handler that answers what it is told, counting runs. */
    private function raw(array $body): RequestHandlerInterface
    {
        return new class($this->runs, $body) implements RequestHandlerInterface {
            public function __construct(private array &$runs, private array $body)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->runs[] = ['message' => [], 'taskId' => ''];

                return new Response(200, ['Content-Type' => 'application/json'], json_encode(['jsonrpc' => '2.0', 'id' => json_decode((string) $request->getBody(), true)['id']] + $this->body));
            }
        };
    }

    private static function headers(string $version = A2a::V03, bool $activated = true): array
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($activated) {
            $headers[A2a::V03 === $version ? 'X-A2A-Extensions' : 'A2A-Extensions'] = A2a::EXTENSION_V02;
        }
        if (A2a::V10 === $version) {
            $headers['A2A-Version'] = '1.0';
        }

        return $headers;
    }

    /** The buyer's request: check this wallet. */
    private static function ask(array $extra = [], string $version = A2a::V03, bool $activated = true, mixed $id = 1): ServerRequest
    {
        $parts = A2a::V03 === $version ? [['kind' => 'data', 'data' => ['skill' => 'sellercheck', 'address' => '0xabc']]] : [['data' => ['skill' => 'sellercheck', 'address' => '0xabc']]];
        $message = $extra + ['role' => A2a::V03 === $version ? 'user' : 'ROLE_USER', 'messageId' => 'm-1', 'parts' => $parts];

        return new ServerRequest('POST', 'https://ombu.example/a2a', self::headers($version, $activated), json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => A2a::V03 === $version ? 'message/send' : 'SendMessage', 'params' => ['message' => $message]]));
    }

    /** The buyer's answer on a task: a payment, a rejection, or nothing. */
    private static function answerOn(array $task, array $metadata, string $version = A2a::V03, array $extra = []): ServerRequest
    {
        $message = $extra + ['role' => A2a::V03 === $version ? 'user' : 'ROLE_USER', 'messageId' => 'm-'.bin2hex(random_bytes(4)), 'taskId' => $task['id'], 'contextId' => $task['contextId'], 'parts' => [A2a::V03 === $version ? ['kind' => 'text', 'text' => 'Here is the payment.'] : ['text' => 'Here is the payment.']], 'metadata' => $metadata];

        return new ServerRequest('POST', 'https://ombu.example/a2a', self::headers($version), json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => A2a::V03 === $version ? 'message/send' : 'SendMessage', 'params' => ['message' => $message]]));
    }

    private static function out(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));

        return json_decode((string) $response->getBody(), true);
    }

    /** Asks, and returns the task that asks for payment. */
    private function offered(string $version = A2a::V03): array
    {
        return self::out($this->middleware()->process(self::ask(version: $version), $this->server()))['result'];
    }

    private function pay(array $task, string $version = A2a::V03, ?\Closure $tamper = null): ServerRequest
    {
        $required = $task['status']['message']['metadata'][A2a::REQUIRED];
        $payment = (new EvmExact(new Signer(self::BUYER_KEY), fn (): int => $this->now))->pay($required, $required['accepts'][0]);
        if (null !== $tamper) {
            $payment = $tamper($payment);
        }

        return self::answerOn($task, [A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => $payment], $version);
    }

    // --- Free and unrelated calls --------------------------------------------------------------------------

    public function testAFreeMessagePassesThroughWithoutTheExtension(): void
    {
        $request = new ServerRequest('POST', 'https://ombu.example/a2a', ['Content-Type' => 'application/json'], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'message/send', 'params' => ['message' => ['role' => 'user', 'messageId' => 'm', 'parts' => [['kind' => 'text', 'text' => 'hello']]]]]));
        $task = self::out($this->middleware()->process($request, $this->server()))['result'];
        self::assertSame('completed', $task['status']['state']);
        self::assertArrayNotHasKey('metadata', $task['status']['message']);
        self::assertCount(1, $this->runs);
        self::assertSame(0, $this->settles);
    }

    public function testGetTaskAndAnythingUnparsableGoToTheServer(): void
    {
        $get = new ServerRequest('POST', 'https://ombu.example/a2a', ['Content-Type' => 'application/json'], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tasks/get', 'params' => ['id' => 'nope']]));
        self::assertSame(A2a::TASK_NOT_FOUND, self::out($this->middleware()->process($get, $this->server()))['error']['code']);
        $bad = new ServerRequest('POST', 'https://ombu.example/a2a', [], '{bad');
        self::assertSame(A2a::PARSE_ERROR, self::out($this->middleware()->process($bad, $this->server()))['error']['code']);
        $card = new ServerRequest('GET', 'https://ombu.example/.well-known/agent-card.json');
        self::assertSame(200, $this->middleware()->process($card, $this->server())->getStatusCode());
    }

    // --- The offer --------------------------------------------------------------------------------------------

    public function testAPricedMessageWithoutTheExtensionIsExtensionRequired(): void
    {
        $out = self::out($this->middleware()->process(self::ask(activated: false), $this->server()));
        self::assertSame(A2a::EXTENSION_REQUIRED, $out['error']['code']);
        self::assertSame(A2a::EXTENSIONS, $out['error']['data']['extensions']);
        self::assertSame([], $this->runs);
    }

    public function testAPricedMessageGetsAnInputRequiredTaskAndNothingRuns(): void
    {
        $task = $this->offered();
        self::assertSame('task', $task['kind']);
        self::assertSame('input-required', $task['status']['state']);
        $meta = $task['status']['message']['metadata'];
        self::assertSame(A2a::PAYMENT_REQUIRED, $meta[A2a::STATUS]);
        self::assertSame(2, $meta[A2a::REQUIRED]['x402Version']);
        self::assertSame([$this->offer], $meta[A2a::REQUIRED]['accepts']);
        self::assertSame('https://ombu.example/a2a', $meta[A2a::REQUIRED]['resource']['url']);
        self::assertArrayNotHasKey(A2a::RECEIPTS, $meta);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $task['id']);
        self::assertSame([], $this->runs);
        self::assertSame(0, $this->settles);
    }

    public function testTheOfferIsWrittenIn10ForA10Client(): void
    {
        $task = $this->offered(A2a::V10);
        self::assertArrayNotHasKey('kind', $task);
        self::assertSame('TASK_STATE_INPUT_REQUIRED', $task['status']['state']);
        self::assertSame(A2a::PAYMENT_REQUIRED, $task['status']['message']['metadata'][A2a::STATUS]);
    }

    public function testTheTaskKeepsTheOfferAndTheBuyersRequest(): void
    {
        $task = $this->offered();
        $record = $this->tasks->get($task['id']);
        self::assertSame([$this->offer], $record['x402']['accepts']);
        self::assertSame([['data' => ['skill' => 'sellercheck', 'address' => '0xabc']]], $record['x402']['message']['parts']);
        self::assertSame(A2a::INPUT_REQUIRED, $record['task']['status']['state']);
    }

    public function testAResourceClosureDescribesTheSale(): void
    {
        $mw = $this->middleware(hooks: ['resource' => fn (array $message): array => ['url' => 'https://ombu.example/skills/sellercheck', 'description' => 'Seller check']]);
        $task = self::out($mw->process(self::ask(), $this->server()))['result'];
        self::assertSame('https://ombu.example/skills/sellercheck', $task['status']['message']['metadata'][A2a::REQUIRED]['resource']['url']);
    }

    public function testValidateRefusesBeforeAnythingIsOfferedOrStored(): void
    {
        $mw = $this->middleware(hooks: ['validate' => fn (array $message): ?string => 'address is not a wallet']);
        $out = self::out($mw->process(self::ask(), $this->server()));
        self::assertSame(A2a::INVALID_PARAMS, $out['error']['code']);
        self::assertSame('invalid_params', $out['error']['data']['reason']);
        self::assertSame([], $this->runs);
    }

    public function testAPausedSellerOffersNothing(): void
    {
        $file = sys_get_temp_dir().'/x402-stop-'.bin2hex(random_bytes(4));
        touch($file);
        try {
            $out = self::out($this->middleware(hooks: ['stop' => new Stop($file)])->process(self::ask(), $this->server()));
        } finally {
            unlink($file);
        }
        self::assertSame(-32000, $out['error']['code']);
        self::assertSame(Stop::REASON, $out['error']['data']['reason']);
    }

    public function testAClientCannotChooseTheTaskIdOfAPricedRequest(): void
    {
        $out = self::out($this->middleware()->process(self::ask(['taskId' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479']), $this->server()));
        self::assertSame(A2a::TASK_NOT_FOUND, $out['error']['code']);
        self::assertSame([], $this->runs);
    }

    // --- The payment ----------------------------------------------------------------------------------------

    public function testAPaymentRunsTheOriginalRequestAndCarriesTheReceipt(): void
    {
        $task = $this->offered();
        $done = self::out($this->middleware()->process($this->pay($task), $this->server()))['result'];
        self::assertSame($task['id'], $done['id']);
        self::assertSame('completed', $done['status']['state']);
        $meta = $done['status']['message']['metadata'];
        self::assertSame(A2a::PAYMENT_COMPLETED, $meta[A2a::STATUS]);
        self::assertCount(1, $meta[A2a::RECEIPTS]);
        self::assertTrue($meta[A2a::RECEIPTS][0]['success']);
        self::assertSame(self::BUYER, $meta[A2a::RECEIPTS][0]['payer']);
        self::assertSame([['kind' => 'data', 'data' => ['sanctioned' => false]]], $done['artifacts'][0]['parts']);
        // The executor saw what the buyer asked for, not the payment message.
        self::assertCount(1, $this->runs);
        self::assertSame([['data' => ['skill' => 'sellercheck', 'address' => '0xabc']]], $this->runs[0]['message']['parts']);
        self::assertSame($task['id'], $this->runs[0]['taskId']);
        self::assertSame(1, $this->settles);
    }

    public function testThePaidTaskIsKeptWithItsReceiptForGetTask(): void
    {
        $task = $this->offered();
        $this->middleware()->process($this->pay($task), $this->server());
        $get = new ServerRequest('POST', 'https://ombu.example/a2a', ['A2A-Version' => '1.0'], json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'GetTask', 'params' => ['id' => $task['id']]]));
        $stored = self::out($this->middleware()->process($get, $this->server()))['result'];
        self::assertSame('TASK_STATE_COMPLETED', $stored['status']['state']);
        self::assertTrue($stored['status']['message']['metadata'][A2a::RECEIPTS][0]['success']);
    }

    public function testTheWholeFlowWorksIn10(): void
    {
        $task = $this->offered(A2a::V10);
        $done = self::out($this->middleware()->process($this->pay($task, A2a::V10), $this->server()))['result'];
        self::assertSame('TASK_STATE_COMPLETED', $done['status']['state']);
        self::assertSame(A2a::PAYMENT_COMPLETED, $done['status']['message']['metadata'][A2a::STATUS]);
    }

    public function testThePaymentIsCheckedAgainstWhatWasOfferedForThatTaskNotTodaysPrice(): void
    {
        $task = $this->offered();
        // The price changed (or the skill went free) after the offer: the task's own offer still holds.
        $this->offer = Networks::requirements('eip155:84532', '5.00', '0x000000000000000000000000000000000000dEaD');
        $done = self::out($this->middleware()->process($this->pay($task), $this->server()))['result'];
        self::assertSame('completed', $done['status']['state']);
    }

    public function testAPaymentForAnOfferNotMadeOnThatTaskFails(): void
    {
        $task = $this->offered();
        $request = $this->pay($task, tamper: function (array $p): array {
            $p['accepted']['payTo'] = '0x1111111111111111111111111111111111111111';

            return $p;
        });
        $failed = self::out($this->middleware()->process($request, $this->server()))['result'];
        self::assertSame('input-required', $failed['status']['state']);
        self::assertSame(A2a::PAYMENT_FAILED, $failed['status']['message']['metadata'][A2a::STATUS]);
        self::assertSame([$this->offer], $failed['status']['message']['metadata'][A2a::REQUIRED]['accepts']);
        self::assertSame([], $this->runs);
        self::assertSame(0, $this->settles);
    }

    public function testATamperedSignatureFailsWithTheSpecsCodeAndAFailedReceipt(): void
    {
        $task = $this->offered();
        $request = $this->pay($task, tamper: function (array $p): array {
            $p['payload']['authorization']['value'] = '1';

            return $p;
        });
        $meta = self::out($this->middleware()->process($request, $this->server()))['result']['status']['message']['metadata'];
        self::assertSame(A2a::PAYMENT_FAILED, $meta[A2a::STATUS]);
        self::assertContains($meta[A2a::ERROR], ['INVALID_SIGNATURE', 'INVALID_AMOUNT']);
        self::assertFalse($meta[A2a::RECEIPTS][0]['success']);
        self::assertSame('', $meta[A2a::RECEIPTS][0]['transaction']);
        self::assertSame('eip155:84532', $meta[A2a::RECEIPTS][0]['network']);
        self::assertNotSame('', $meta[A2a::RECEIPTS][0]['errorReason']);
        self::assertSame([], $this->runs);
    }

    public function testAnX402V1PaymentFailsAsAnUnsupportedVersion(): void
    {
        $task = $this->offered();
        $request = $this->pay($task, tamper: fn (array $p): array => ['x402Version' => 1] + $p);
        $meta = self::out($this->middleware()->process($request, $this->server()))['result']['status']['message']['metadata'];
        self::assertSame('INVALID_X402_VERSION', $meta[A2a::ERROR]);
        self::assertSame([], $this->runs);
    }

    public function testOurReasonsMapToTheSpecsCodes(): void
    {
        self::assertSame('INVALID_SIGNATURE', X402A2aMiddleware::ERRORS['invalid_exact_evm_payload_signature']);
        self::assertSame('EXPIRED_PAYMENT', X402A2aMiddleware::ERRORS['invalid_exact_evm_payload_authorization_valid_before']);
        self::assertSame('DUPLICATE_NONCE', X402A2aMiddleware::ERRORS['already_settled']);
        self::assertSame('DUPLICATE_NONCE', X402A2aMiddleware::ERRORS['duplicate_settlement']);
        self::assertSame('NETWORK_MISMATCH', X402A2aMiddleware::ERRORS['invalid_network']);
        self::assertSame('INVALID_AMOUNT', X402A2aMiddleware::ERRORS['invalid_exact_evm_payload_authorization_value_mismatch']);
        self::assertSame('INSUFFICIENT_FUNDS', X402A2aMiddleware::ERRORS['insufficient_funds']);
        self::assertSame('SETTLEMENT_FAILED', X402A2aMiddleware::ERRORS['unexpected_settle_error']);
        self::assertSame('INVALID_X402_VERSION', X402A2aMiddleware::code('invalid_x402_version'));
        self::assertSame('INVALID_SIGNATURE', X402A2aMiddleware::code('invalid_exact_evm_payload_signature'));
    }

    public function testAnExpiredSignatureIsExpiredPayment(): void
    {
        $task = $this->offered();
        $required = $task['status']['message']['metadata'][A2a::REQUIRED];
        $old = (new EvmExact(new Signer(self::BUYER_KEY), fn (): int => $this->now - 7200))->pay($required, $required['accepts'][0]);
        $meta = self::out($this->middleware()->process(self::answerOn($task, [A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => $old]), $this->server()))['result']['status']['message']['metadata'];
        self::assertSame('EXPIRED_PAYMENT', $meta[A2a::ERROR]);
        self::assertSame([], $this->runs);
    }

    public function testAPayerRefusalChargesAndRunsNothing(): void
    {
        $task = $this->offered();
        $mw = $this->middleware(hooks: ['payer' => fn (array $message, string $payer): ?string => 'payer_blocked']);
        $meta = self::out($mw->process($this->pay($task), $this->server()))['result']['status']['message']['metadata'];
        self::assertSame(A2a::PAYMENT_FAILED, $meta[A2a::STATUS]);
        self::assertSame(0, $this->settles);
        self::assertSame([], $this->runs);
    }

    // --- Replays and abuse ----------------------------------------------------------------------------------

    public function testTheSamePaymentAgainGetsTheSameTaskWithoutRunningOrSettlingAgain(): void
    {
        $task = $this->offered();
        $pay = $this->pay($task);
        $first = self::out($this->middleware()->process($pay, $this->server()))['result'];
        $again = self::out($this->middleware()->process($pay, $this->server()))['result'];
        self::assertSame($first['status']['message']['metadata'][A2a::RECEIPTS], $again['status']['message']['metadata'][A2a::RECEIPTS]);
        self::assertSame('completed', $again['status']['state']);
        self::assertCount(1, $this->runs);
        self::assertSame(1, $this->settles);
    }

    public function testOnePaymentCannotBuyTwoTasks(): void
    {
        $first = $this->offered();
        $pay = $this->pay($first);
        $this->middleware()->process($pay, $this->server());
        $second = $this->offered();
        $payload = json_decode((string) $pay->getBody(), true)['params']['message']['metadata'][A2a::PAYLOAD];
        $out = self::out($this->middleware()->process(self::answerOn($second, [A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => $payload]), $this->server()))['result'];
        self::assertSame(A2a::PAYMENT_FAILED, $out['status']['message']['metadata'][A2a::STATUS]);
        self::assertSame('DUPLICATE_NONCE', $out['status']['message']['metadata'][A2a::ERROR]);
        self::assertCount(1, $this->runs);
        self::assertSame(1, $this->settles);
    }

    public function testAPaymentForAnUnknownTaskIsTaskNotFound(): void
    {
        $task = $this->offered();
        $task['id'] = 'f47ac10b-58cc-4372-a567-0e02b2c3d479';
        self::assertSame(A2a::TASK_NOT_FOUND, self::out($this->middleware()->process($this->pay($task), $this->server()))['error']['code']);
        self::assertSame(0, $this->settles);
    }

    public function testAnOfferExpires(): void
    {
        $task = $this->offered();
        $pay = $this->pay($task);
        $this->now += X402A2aMiddleware::TTL + 1;
        self::assertSame(A2a::TASK_NOT_FOUND, self::out($this->middleware()->process($pay, $this->server()))['error']['code']);
        self::assertSame(0, $this->settles);
    }

    public function testAPaymentFromAnotherContextIsRefused(): void
    {
        $task = $this->offered();
        $task['contextId'] = 'someone-else';
        self::assertSame(A2a::INVALID_PARAMS, self::out($this->middleware()->process($this->pay($task), $this->server()))['error']['code']);
        self::assertSame(0, $this->settles);
    }

    public function testAMessageOnAPricedTaskWithoutPaymentIsOfferedAgainNotRun(): void
    {
        $task = $this->offered();
        $sneak = self::answerOn($task, []);
        $again = self::out($this->middleware()->process($sneak, $this->server()))['result'];
        self::assertSame('input-required', $again['status']['state']);
        self::assertSame(A2a::PAYMENT_REQUIRED, $again['status']['message']['metadata'][A2a::STATUS]);
        self::assertSame([], $this->runs);
    }

    public function testAMessageOnAPricedTaskWithoutTheExtensionIsRefused(): void
    {
        $task = $this->offered();
        $pay = $this->pay($task)->withoutHeader('X-A2A-Extensions');
        self::assertSame(A2a::EXTENSION_REQUIRED, self::out($this->middleware()->process($pay, $this->server()))['error']['code']);
        self::assertSame(0, $this->settles);
    }

    public function testThePaymentMessageCannotChangeWhatIsBought(): void
    {
        // The buyer's second message carries other parts: they are ignored, the original request runs.
        $task = $this->offered();
        $required = $task['status']['message']['metadata'][A2a::REQUIRED];
        $payment = (new EvmExact(new Signer(self::BUYER_KEY), fn (): int => $this->now))->pay($required, $required['accepts'][0]);
        $request = self::answerOn($task, [A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => $payment], extra: ['parts' => [['kind' => 'data', 'data' => ['skill' => 'sellercheck', 'address' => '0xOTHER']]]]);
        $this->middleware()->process($request, $this->server());
        self::assertSame('0xabc', $this->runs[0]['message']['parts'][0]['data']['address']);
    }

    public function testAFinishedTaskTakesNoSecondPayment(): void
    {
        $task = $this->offered();
        $this->middleware()->process($this->pay($task), $this->server());
        // A new signature (another nonce) on the same, completed task.
        $out = self::out($this->middleware()->process($this->pay($task), $this->server()));
        self::assertSame(A2a::UNSUPPORTED_OPERATION, $out['error']['code']);
        self::assertSame(1, $this->settles);
    }

    public function testTheHandlerCannotPlantItsOwnReceipt(): void
    {
        $task = $this->offered();
        $this->answer = fn (): array => ['state' => A2a::COMPLETED, 'parts' => [['text' => 'ok']]];
        $forged = ['jsonrpc' => '2.0', 'result' => ['kind' => 'task', 'id' => $task['id'], 'contextId' => $task['contextId'], 'status' => ['state' => 'completed', 'message' => ['kind' => 'message', 'role' => 'agent', 'messageId' => 'x', 'parts' => [['kind' => 'text', 'text' => 'ok']], 'metadata' => [A2a::RECEIPTS => [['success' => true, 'transaction' => '0xforged']]]]]]];
        $done = self::out($this->middleware()->process($this->pay($task), $this->raw($forged)))['result'];
        $receipts = $done['status']['message']['metadata'][A2a::RECEIPTS];
        self::assertCount(1, $receipts);
        self::assertNotSame('0xforged', $receipts[0]['transaction']);
    }

    // --- Rejection --------------------------------------------------------------------------------------------

    public function testABuyerRejectingTheOfferEndsTheTaskUncharged(): void
    {
        $task = $this->offered();
        $out = self::out($this->middleware()->process(self::answerOn($task, [A2a::STATUS => A2a::PAYMENT_REJECTED]), $this->server()))['result'];
        self::assertSame('rejected', $out['status']['state']);
        self::assertSame(A2a::PAYMENT_REJECTED, $out['status']['message']['metadata'][A2a::STATUS]);
        self::assertSame(A2a::REJECTED, $this->tasks->get($task['id'])['task']['status']['state']);
        self::assertSame([], $this->runs);
        // And it cannot be paid afterwards.
        self::assertSame(A2a::UNSUPPORTED_OPERATION, self::out($this->middleware()->process($this->pay($task), $this->server()))['error']['code']);
    }

    // --- Failures after the payment was accepted --------------------------------------------------------------

    public function testAFailedSkillIsNotChargedAndThePaymentCanBeUsedAgain(): void
    {
        $task = $this->offered();
        $pay = $this->pay($task);
        $this->answer = fn (): array => ['state' => A2a::FAILED, 'parts' => [['text' => 'index down']]];
        $failed = self::out($this->middleware()->process($pay, $this->server()))['result'];
        self::assertSame('failed', $failed['status']['state']);
        self::assertSame([], $failed['status']['message']['metadata'][A2a::RECEIPTS]);
        self::assertSame(0, $this->settles);
    }

    public function testAThrowingExecutorIsNotCharged(): void
    {
        $task = $this->offered();
        $this->answer = fn (): array => throw new \RuntimeException('boom');
        $out = self::out($this->middleware()->process($this->pay($task), $this->server()))['result'];
        self::assertSame('failed', $out['status']['state']);
        self::assertSame(0, $this->settles);
    }

    public function testAJsonRpcErrorFromTheHandlerIsNotCharged(): void
    {
        $task = $this->offered();
        $out = self::out($this->middleware()->process($this->pay($task), $this->raw(['error' => ['code' => A2a::INTERNAL_ERROR, 'message' => 'Internal error']])));
        self::assertSame(A2a::INTERNAL_ERROR, $out['error']['code']);
        self::assertSame(0, $this->settles);
    }

    public function testAHandlerAnswerThatIsNotATaskIsNotCharged(): void
    {
        $task = $this->offered();
        $out = self::out($this->middleware()->process($this->pay($task), $this->raw(['result' => ['kind' => 'message', 'role' => 'agent', 'messageId' => 'x', 'parts' => [['kind' => 'text', 'text' => 'free?']]]])));
        self::assertSame(0, $this->settles);
        self::assertStringNotContainsString('free?', json_encode($out));
    }

    public function testAFailedSettleWithholdsTheResult(): void
    {
        $task = $this->offered();
        $mw = $this->middleware(fn (array $payment, array $req): array => ['success' => false, 'errorReason' => 'unexpected_settle_error', 'transaction' => '', 'network' => $req['network']]);
        $out = self::out($mw->process($this->pay($task), $this->server()))['result'];
        self::assertSame('input-required', $out['status']['state']);
        self::assertSame('SETTLEMENT_FAILED', $out['status']['message']['metadata'][A2a::ERROR]);
        self::assertArrayNotHasKey('artifacts', $out);
        self::assertStringNotContainsString('sanctioned', json_encode($out));
        self::assertSame(A2a::INPUT_REQUIRED, $this->tasks->get($task['id'])['task']['status']['state']);
    }

    public function testAThrowingFacilitatorWithholdsTheResult(): void
    {
        $task = $this->offered();
        $mw = $this->middleware(fn (): array => throw new \RuntimeException('facilitator down, key=secret'));
        $json = (string) $mw->process($this->pay($task), $this->server())->getBody();
        self::assertStringNotContainsString('sanctioned', $json);
        self::assertStringNotContainsString('secret', $json);
    }

    public function testUpfrontSettlesBeforeTheSkillRunsAndKeepsTheReceiptIfItFails(): void
    {
        $this->offer['extra']['paymentFlow'] = 'upfront';
        $task = $this->offered();
        $this->answer = function (): array {
            self::assertSame(1, $this->settles, 'settled before the skill ran');

            return ['state' => A2a::FAILED, 'parts' => [['text' => 'down']]];
        };
        $out = self::out($this->middleware()->process($this->pay($task), $this->server()))['result'];
        self::assertSame('failed', $out['status']['state']);
        // The money moved: the buyer gets the receipt with the failure.
        self::assertTrue($out['status']['message']['metadata'][A2a::RECEIPTS][0]['success']);
        self::assertSame(A2a::PAYMENT_COMPLETED, $out['status']['message']['metadata'][A2a::STATUS]);
    }

    public function testAPausedSellerTakesNoPayment(): void
    {
        $task = $this->offered();
        $file = sys_get_temp_dir().'/x402-stop-'.bin2hex(random_bytes(4));
        touch($file);
        try {
            $out = self::out($this->middleware(hooks: ['stop' => new Stop($file)])->process($this->pay($task), $this->server()));
        } finally {
            unlink($file);
        }
        self::assertSame(Stop::REASON, $out['error']['data']['reason']);
        self::assertSame(0, $this->settles);
    }

    // --- Audit 2026-11-27 (x402-reviewer) ---------------------------------------------------------------------

    public function testAPricedMessageCannotRideOnAnOpenFreeTask(): void
    {
        // Critical: a free message left its task open; the priced request sent on that task must not run unpaid.
        $this->answer = fn (): array => ['state' => A2a::INPUT_REQUIRED, 'parts' => [['text' => 'anything else?']]];
        $free = new ServerRequest('POST', 'https://ombu.example/a2a', self::headers(), json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'message/send', 'params' => ['message' => ['role' => 'user', 'messageId' => 'm-0', 'parts' => [['kind' => 'text', 'text' => 'hello']]]]]));
        $open = self::out($this->middleware()->process($free, $this->server()))['result'];
        self::assertSame('input-required', $open['status']['state']);
        $this->answer = fn (): array => ['state' => A2a::COMPLETED, 'parts' => [['text' => 'paid secret']]];

        $sneak = self::out($this->middleware()->process(self::ask(['taskId' => $open['id'], 'contextId' => $open['contextId'], 'messageId' => 'm-1']), $this->server()));
        self::assertStringNotContainsString('paid secret', json_encode($sneak));
        self::assertSame(A2a::UNSUPPORTED_OPERATION, $sneak['error']['code']);
        self::assertCount(1, $this->runs, 'only the free message ran');
        self::assertSame(0, $this->settles);
    }

    public function testASecondPaymentOnATaskWhileTheFirstRunsIsRefused(): void
    {
        // High: a buyer whose client timed out pays again with a fresh signature while the first still runs.
        $task = $this->offered();
        $second = $this->pay($task);
        $inner = null;
        $this->answer = function () use ($second, &$inner): array {
            if (null === $inner) {
                $inner = self::out($this->middleware()->process($second, $this->server()));
            }

            return ['state' => A2a::COMPLETED, 'parts' => [['text' => 'clean']]];
        };
        $outer = self::out($this->middleware()->process($this->pay($task), $this->server()))['result'];
        self::assertSame('completed', $outer['status']['state']);
        self::assertNotSame('completed', $inner['result']['status']['state'] ?? null);
        self::assertSame('IN_PROGRESS', $inner['result']['status']['message']['metadata'][A2a::ERROR] ?? null);
        self::assertCount(1, $this->runs);
        self::assertSame(1, $this->settles);
    }

    public function testAnUpfrontChargeNotYetDeliveredCannotBeCanceled(): void
    {
        // Low: canceling would strand money that already moved; the retry must still deliver it.
        $this->offer['extra']['paymentFlow'] = 'upfront';
        $task = $this->offered();
        $pay = $this->pay($task);
        $this->answer = fn (): array => throw new \RuntimeException('down');
        $this->middleware()->process($pay, $this->server());
        self::assertSame(1, $this->settles);

        $cancel = new ServerRequest('POST', 'https://ombu.example/a2a', self::headers(), json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tasks/cancel', 'params' => ['id' => $task['id']]]));
        self::assertSame(A2a::TASK_NOT_CANCELABLE, self::out($this->middleware()->process($cancel, $this->server()))['error']['code']);

        $this->answer = fn (): array => ['state' => A2a::COMPLETED, 'parts' => [['text' => 'clean']]];
        $done = self::out($this->middleware()->process($pay, $this->server()))['result'];
        self::assertSame('completed', $done['status']['state']);
        self::assertSame(1, $this->settles, 'delivered without a second charge');
    }

    // --- Second audit 2026-11-27 (x402-reviewer) --------------------------------------------------------------

    public function testAPendingPaymentKeepsTheTaskFromASecondOneAfterItsSignatureExpires(): void
    {
        // High: the task's lock outlived only the signature, not the money in flight.
        $task = $this->offered();
        $pending = fn (array $payment, array $req): array => ['success' => false, 'errorReason' => 'settlement_pending', 'transaction' => '0x'.str_repeat('a', 64), 'network' => $req['network']];
        $this->middleware($pending)->process($this->pay($task), $this->server());
        self::assertSame(1, $this->settles);

        $this->now += 700;
        $out = self::out($this->middleware()->process($this->pay($task), $this->server()));
        self::assertSame(1, $this->settles, 'no second charge for the same task');
        self::assertNotSame('completed', $out['result']['status']['state'] ?? null);
        self::assertCount(1, $this->runs);
    }

    public function testAnUpfrontChargeIsStillDeliveredAfterItsSignatureExpires(): void
    {
        // Medium: charged upfront, the skill failed; the retry must deliver, however late, and nothing else is charged.
        $this->offer['extra']['paymentFlow'] = 'upfront';
        $task = $this->offered();
        $pay = $this->pay($task);
        $this->answer = fn (): array => throw new \RuntimeException('down');
        $this->middleware()->process($pay, $this->server());
        self::assertSame(1, $this->settles);

        $this->now += 700;
        $this->answer = fn (): array => ['state' => A2a::COMPLETED, 'parts' => [['text' => 'clean']]];
        $other = self::out($this->middleware()->process($this->pay($task), $this->server()));
        self::assertNotSame('completed', $other['result']['status']['state'] ?? null, 'a second payment is refused');
        $done = self::out($this->middleware()->process($pay, $this->server()))['result'];
        self::assertSame('completed', $done['status']['state']);
        self::assertSame(1, $this->settles);
    }

    public function testACancelDuringTheUpfrontSettleIsRefused(): void
    {
        // Low/Medium: the cancel was checked before the settle marked the task, then wrote a stale record.
        $this->offer['extra']['paymentFlow'] = 'upfront';
        $task = $this->offered();
        $cancel = new ServerRequest('POST', 'https://ombu.example/a2a', self::headers(), json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tasks/cancel', 'params' => ['id' => $task['id']]]));
        $canceled = null;
        $settle = function (array $payment, array $req) use ($cancel, &$canceled): array {
            $canceled = self::out($this->middleware()->process($cancel, $this->server()));

            return Settlement::mock()($payment, $req);
        };
        $done = self::out($this->middleware($settle)->process($this->pay($task), $this->server()))['result'];
        self::assertSame(A2a::TASK_NOT_CANCELABLE, $canceled['error']['code'] ?? null);
        self::assertSame('completed', $done['status']['state']);
    }

    public function testNothingIsChargedWhenTheTaskCannotBeMarkedFirst(): void
    {
        // Fail closed: the mark that the task's money is moving is written before the settle, or nothing moves.
        $this->offer['extra']['paymentFlow'] = 'upfront';
        $task = $this->offered();
        $real = $this->tasks;
        $this->tasks = new class($real) implements \Quebracho\X402\A2aTaskStore {
            public function __construct(private readonly \Quebracho\X402\A2aTaskStore $real)
            {
            }

            public function get(string $id): ?array
            {
                return $this->real->get($id);
            }

            public function put(string $id, array $record, int $ttl): void
            {
                if (isset($record['x402'][X402A2aMiddleware::CHARGED])) {
                    throw new \Quebracho\X402\LedgerUnavailableException('store down');
                }
                $this->real->put($id, $record, $ttl);
            }
        };
        $out = self::out($this->middleware()->process($this->pay($task), $this->server()));
        self::assertSame(0, $this->settles);
        self::assertSame([], $this->runs);
        self::assertNotSame('completed', $out['result']['status']['state'] ?? null);
    }

    public function testASlowSkillKeepsTheTaskFromASecondPayment(): void
    {
        // The task claim lasted only as long as the first signature: a skill slower than that let a second one in.
        $task = $this->offered();
        $inner = null;
        $this->answer = function () use ($task, &$inner): array {
            if (null === $inner) {
                $this->now += 120;
                $inner = self::out($this->middleware()->process($this->pay($task), $this->server()));
            }

            return ['state' => A2a::COMPLETED, 'parts' => [['text' => 'clean']]];
        };
        $outer = self::out($this->middleware()->process($this->pay($task), $this->server()))['result'];
        self::assertSame('completed', $outer['status']['state']);
        self::assertSame('IN_PROGRESS', $inner['result']['status']['message']['metadata'][A2a::ERROR] ?? null);
        self::assertSame(1, $this->settles);
        self::assertCount(1, $this->runs);
    }

    public function testTheOfferLivesFifteenMinutesByDefault(): void
    {
        self::assertSame(900, X402A2aMiddleware::TTL);
    }
}
