<?php

declare(strict_types=1);

namespace Quebracho\X402\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Quebracho\X402\A2a;
use Quebracho\X402\A2aExecutor;
use Quebracho\X402\A2aServer;
use Quebracho\X402\AgentCard;
use Quebracho\X402\CacheTaskStore;

/**
 * A minimal A2A JSON-RPC server (SendMessage, GetTask, CancelTask) over one executor, PSR-15.
 */
final class A2aServerTest extends TestCase
{
    private CacheTaskStore $tasks;
    /** @var list<array{message: array, taskId: string, contextId: string}> */
    private array $runs = [];
    private \Closure $answer;

    protected function setUp(): void
    {
        $this->tasks = new CacheTaskStore(new ArrayCache(), fn (): int => 1_900_000_000);
        $this->answer = fn (): array => ['state' => A2a::COMPLETED, 'parts' => [['text' => 'done']], 'artifacts' => [['artifactId' => 'r', 'parts' => [['data' => ['ok' => true]]]]]];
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
                $this->runs[] = ['message' => $message, 'taskId' => $taskId, 'contextId' => $contextId];

                return ($this->answer)();
            }
        };
        $card = new AgentCard('Ombú', 'Market.', 'https://ombu.example/a2a', '1.0.0', [['id' => 'search', 'name' => 'Search', 'description' => 'Searches.', 'tags' => []]]);

        return new A2aServer($executor, $this->tasks, $card, $f, $f, clock: fn (): int => 1_900_000_000);
    }

    private static function rpc(string $method, array $params, array $headers = [], mixed $id = 1): ServerRequest
    {
        return new ServerRequest('POST', 'https://ombu.example/a2a', $headers + ['Content-Type' => 'application/json'], json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]));
    }

    private static function send(array $extra = [], array $headers = []): ServerRequest
    {
        return self::rpc('message/send', ['message' => $extra + ['kind' => 'message', 'role' => 'user', 'messageId' => 'm-1', 'parts' => [['kind' => 'text', 'text' => 'find wallets']]]], $headers);
    }

    private static function body(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));

        return json_decode((string) $response->getBody(), true);
    }

    public function testItIsAPsr15Handler(): void
    {
        self::assertInstanceOf(RequestHandlerInterface::class, $this->server());
    }

    // --- Agent card ---------------------------------------------------------------------------------------

    public function testTheCardIsServedAtTheWellKnownPaths(): void
    {
        foreach (['/.well-known/agent-card.json', '/.well-known/agent.json'] as $path) {
            $response = $this->server()->handle(new ServerRequest('GET', 'https://ombu.example'.$path));
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertSame('Ombú', json_decode((string) $response->getBody(), true)['name']);
        }
    }

    public function testOtherVerbsAreNotAllowed(): void
    {
        foreach (['GET', 'PUT', 'DELETE'] as $verb) {
            $response = $this->server()->handle(new ServerRequest($verb, 'https://ombu.example/a2a'));
            self::assertSame(405, $response->getStatusCode(), $verb);
            self::assertSame('POST', $response->getHeaderLine('Allow'));
        }
    }

    // --- SendMessage ----------------------------------------------------------------------------------------

    public function testANewMessageMakesACompletedTaskIn03(): void
    {
        $out = self::body($this->server()->handle(self::send()));
        self::assertSame(1, $out['id']);
        $task = $out['result'];
        self::assertSame('task', $task['kind']);
        self::assertSame('completed', $task['status']['state']);
        self::assertSame([['kind' => 'text', 'text' => 'done']], $task['status']['message']['parts']);
        self::assertSame('agent', $task['status']['message']['role']);
        self::assertSame($task['id'], $task['status']['message']['taskId']);
        self::assertSame([['kind' => 'data', 'data' => ['ok' => true]]], $task['artifacts'][0]['parts']);
        self::assertSame('2030-03-17T17:46:40Z', $task['status']['timestamp']);
        self::assertCount(1, $this->runs);
        self::assertSame([['text' => 'find wallets']], $this->runs[0]['message']['parts']);
    }

    public function testANewMessageMakesATaskIn10(): void
    {
        $request = self::rpc('SendMessage', ['message' => ['role' => 'ROLE_USER', 'messageId' => 'm-1', 'parts' => [['text' => 'find']]]], ['A2A-Version' => '1.0']);
        $task = self::body($this->server()->handle($request))['result'];
        self::assertArrayNotHasKey('kind', $task);
        self::assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
    }

    public function testTheServerPicksTheTaskIdAndKeepsTheClientsContext(): void
    {
        $task = self::body($this->server()->handle(self::send(['contextId' => 'ctx-9'])))['result'];
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $task['id']);
        self::assertSame('ctx-9', $task['contextId']);
        self::assertSame($task['id'], $this->runs[0]['taskId']);
        self::assertSame('ctx-9', $this->runs[0]['contextId']);
    }

    public function testWithoutAContextTheServerMakesOne(): void
    {
        $task = self::body($this->server()->handle(self::send()))['result'];
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $task['contextId']);
        self::assertNotSame($task['id'], $task['contextId']);
    }

    public function testTheClientsTextIsNeverEchoedBack(): void
    {
        $json = (string) $this->server()->handle(self::send(['parts' => [['kind' => 'text', 'text' => '<script>alert(1)</script>']]]))->getBody();
        self::assertStringNotContainsString('<script>', $json);
        self::assertStringNotContainsString('alert(1)', $json);
    }

    public function testAnUnknownTaskIdIsTaskNotFound(): void
    {
        $out = self::body($this->server()->handle(self::send(['taskId' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479'])));
        self::assertSame(A2a::TASK_NOT_FOUND, $out['error']['code']);
        self::assertSame([], $this->runs);
    }

    public function testAMessageToAFinishedTaskIsUnsupported(): void
    {
        $id = self::body($this->server()->handle(self::send()))['result']['id'];
        $out = self::body($this->server()->handle(self::send(['taskId' => $id, 'messageId' => 'm-2'])));
        self::assertSame(A2a::UNSUPPORTED_OPERATION, $out['error']['code']);
        self::assertCount(1, $this->runs);
    }

    public function testAnInputRequiredTaskContinuesOnTheSameTask(): void
    {
        $this->answer = fn (): array => ['state' => A2a::INPUT_REQUIRED, 'parts' => [['text' => 'which wallet?']]];
        $first = self::body($this->server()->handle(self::send()))['result'];
        self::assertSame('input-required', $first['status']['state']);
        $this->answer = fn (): array => ['state' => A2a::COMPLETED, 'parts' => [['text' => 'done']]];
        $second = self::body($this->server()->handle(self::send(['taskId' => $first['id'], 'contextId' => $first['contextId'], 'messageId' => 'm-2'])))['result'];
        self::assertSame($first['id'], $second['id']);
        self::assertSame('completed', $second['status']['state']);
        self::assertSame($first['id'], $this->runs[1]['taskId']);
    }

    public function testAContinuationInAnotherContextIsRefused(): void
    {
        $this->answer = fn (): array => ['state' => A2a::INPUT_REQUIRED, 'parts' => [['text' => '?']]];
        $first = self::body($this->server()->handle(self::send()))['result'];
        $out = self::body($this->server()->handle(self::send(['taskId' => $first['id'], 'contextId' => 'other', 'messageId' => 'm-2'])));
        self::assertSame(A2a::INVALID_PARAMS, $out['error']['code']);
        self::assertCount(1, $this->runs);
    }

    public function testAnUnpaidX402TaskCannotBeContinuedWithoutTheMiddleware(): void
    {
        // Defense in depth: a task the middleware priced is only run when the middleware says it was paid.
        $this->tasks->put('f47ac10b-58cc-4372-a567-0e02b2c3d479', [
            'task' => ['id' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479', 'contextId' => 'c', 'status' => ['state' => A2a::INPUT_REQUIRED]],
            'x402' => ['accepts' => [['amount' => '10']]],
        ], 900);
        $out = self::body($this->server()->handle(self::send(['taskId' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479', 'contextId' => 'c'])));
        self::assertSame(A2a::UNSUPPORTED_OPERATION, $out['error']['code']);
        self::assertSame([], $this->runs);
    }

    public function testThePaidAttributeLetsThatOneTaskRun(): void
    {
        $id = 'f47ac10b-58cc-4372-a567-0e02b2c3d479';
        $this->tasks->put($id, ['task' => ['id' => $id, 'contextId' => 'c', 'status' => ['state' => A2a::INPUT_REQUIRED]], 'x402' => ['accepts' => []]], 900);
        $request = self::send(['taskId' => $id, 'contextId' => 'c'])->withAttribute(A2a::PAID, $id);
        self::assertSame('completed', self::body($this->server()->handle($request))['result']['status']['state']);
        // The attribute names one task: it does not open another.
        $this->tasks->put('other-task', ['task' => ['id' => 'other-task', 'contextId' => 'c', 'status' => ['state' => A2a::INPUT_REQUIRED]], 'x402' => ['accepts' => []]], 900);
        $out = self::body($this->server()->handle(self::send(['taskId' => 'other-task', 'contextId' => 'c'])->withAttribute(A2a::PAID, $id)));
        self::assertSame(A2a::UNSUPPORTED_OPERATION, $out['error']['code']);
    }

    public function testAThrowingExecutorFailsTheTaskWithoutLeakingTheException(): void
    {
        $this->answer = fn (): array => throw new \RuntimeException('DB password is hunter2');
        $out = self::body($this->server()->handle(self::send()));
        self::assertSame('failed', $out['result']['status']['state']);
        self::assertStringNotContainsString('hunter2', json_encode($out));
        // Kept, so GetTask says what happened.
        self::assertSame(A2a::FAILED, $this->tasks->get($out['result']['id'])['task']['status']['state']);
    }

    public function testAnExecutorAnswerWithABadStateFailsTheTask(): void
    {
        $this->answer = fn (): array => ['state' => 'paid', 'parts' => [['text' => 'x']]];
        self::assertSame('failed', self::body($this->server()->handle(self::send()))['result']['status']['state']);
    }

    public function testAnExecutorAnswerWithBadPartsFailsTheTask(): void
    {
        $this->answer = fn (): array => ['state' => A2a::COMPLETED, 'parts' => [['evil' => 'x']]];
        self::assertSame('failed', self::body($this->server()->handle(self::send()))['result']['status']['state']);
    }

    public function testAProtocolErrorIsAJsonRpcErrorWithHttp200(): void
    {
        $response = $this->server()->handle(new ServerRequest('POST', 'https://ombu.example/a2a', ['Content-Type' => 'application/json'], '{bad'));
        $out = self::body($response);
        self::assertSame(A2a::PARSE_ERROR, $out['error']['code']);
        self::assertNull($out['id']);
    }

    // --- GetTask and CancelTask ----------------------------------------------------------------------------

    public function testGetTaskReturnsTheStoredTaskInTheCallersVersion(): void
    {
        $id = self::body($this->server()->handle(self::send()))['result']['id'];
        $task = self::body($this->server()->handle(self::rpc('GetTask', ['id' => $id], ['A2A-Version' => '1.0'])))['result'];
        self::assertSame($id, $task['id']);
        self::assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
    }

    public function testGetTaskNeverShowsTheSellersOwnRecord(): void
    {
        $id = 'f47ac10b-58cc-4372-a567-0e02b2c3d479';
        $this->tasks->put($id, ['task' => ['id' => $id, 'contextId' => 'c', 'status' => ['state' => A2a::INPUT_REQUIRED]], 'x402' => ['message' => ['parts' => [['text' => 'secret request']]]]], 900);
        $json = (string) $this->server()->handle(self::rpc('tasks/get', ['id' => $id]))->getBody();
        self::assertStringNotContainsString('secret request', $json);
        self::assertStringNotContainsString('"x402"', $json);
    }

    public function testGetTaskOfAnUnknownTaskIsNotFound(): void
    {
        self::assertSame(A2a::TASK_NOT_FOUND, self::body($this->server()->handle(self::rpc('tasks/get', ['id' => 'nope'])))['error']['code']);
    }

    public function testCancelTaskCancelsAnOpenTask(): void
    {
        $this->answer = fn (): array => ['state' => A2a::INPUT_REQUIRED, 'parts' => [['text' => '?']]];
        $id = self::body($this->server()->handle(self::send()))['result']['id'];
        $task = self::body($this->server()->handle(self::rpc('tasks/cancel', ['id' => $id])))['result'];
        self::assertSame('canceled', $task['status']['state']);
        self::assertSame(A2a::CANCELED, $this->tasks->get($id)['task']['status']['state']);
    }

    public function testAFinishedTaskCannotBeCanceled(): void
    {
        $id = self::body($this->server()->handle(self::send()))['result']['id'];
        self::assertSame(A2a::TASK_NOT_CANCELABLE, self::body($this->server()->handle(self::rpc('tasks/cancel', ['id' => $id])))['error']['code']);
    }

    public function testCancelingAnUnknownTaskIsNotFound(): void
    {
        self::assertSame(A2a::TASK_NOT_FOUND, self::body($this->server()->handle(self::rpc('CancelTask', ['id' => 'nope'], ['A2A-Version' => '1.0'])))['error']['code']);
    }
}
