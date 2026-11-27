<?php

declare(strict_types=1);

namespace Quebracho\X402;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * A minimal A2A server over one executor, PSR-15: the agent card (GET /.well-known/agent-card.json and
 * /.well-known/agent.json) and JSON-RPC over POST (SendMessage, GetTask, CancelTask), on A2A 0.3 and 1.0.
 *
 * Every task runs once, synchronously: the executor answers, the task is kept, and the caller gets it. Protocol
 * errors are JSON-RPC errors with HTTP 200. Nothing the buyer wrote and nothing an executor threw is repeated in
 * an answer. A task that is for sale (X402A2aMiddleware keeps it with an `x402` record) is run only for a
 * request the middleware marked A2a::PAID for that task, and the record never leaves the store.
 *
 * Not offered: streaming, push notifications, task history, authenticated cards.
 */
final class A2aServer implements RequestHandlerInterface
{
    /** How long a finished task is kept, in seconds. */
    public const int TTL = 86400;
    /** The paths the agent card is served at. */
    public const array CARD_PATHS = ['/.well-known/agent-card.json', '/.well-known/agent.json'];
    /** What a failed task says: never the exception, never the buyer's text. */
    public const string FAILED_TEXT = 'The request could not be completed.';

    /**
     * @param ClockInterface|\Closure|null $clock  Returns the current Unix time, for timestamps; NULL: the system clock
     * @param int                          $ttl    seconds a task is kept, at least 1
     * @param ?LoggerInterface             $logger gets the class of an exception an executor threw, never its message
     */
    public function __construct(
        private readonly A2aExecutor $executor,
        private readonly A2aTaskStore $tasks,
        private readonly AgentCard $card,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly ClockInterface|\Closure|null $clock = null,
        private readonly int $ttl = self::TTL,
        private readonly ?LoggerInterface $logger = null,
    ) {
        if ($ttl < 1) {
            throw new \InvalidArgumentException('A task is kept at least one second.');
        }
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = $request->getMethod();
        if ('GET' === $method && \in_array($request->getUri()->getPath(), self::CARD_PATHS, true)) {
            return $this->responses->createResponse(200)
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Cache-Control', 'public, max-age=300')
                ->withBody($this->streams->createStream($this->card->json()));
        }
        if ('POST' !== $method) {
            return $this->responses->createResponse(405)->withHeader('Allow', 'POST');
        }
        $id = null;
        try {
            $call = A2a::parse($request);
            $id = $call->id;
            $result = match ($call->method) {
                A2a::SEND_MESSAGE => $this->send($call, $request),
                A2a::GET_TASK => $this->get($call),
                default => $this->cancel($call),
            };

            return $this->json(A2a::result($id, A2a::task($result, $call->version)));
        } catch (A2aError $e) {
            return $this->json(A2a::error($e->id ?? $id, $e->getCode(), $e->getMessage(), $e->data));
        } catch (LedgerUnavailableException) {
            // The store is down: the buyer is told nothing more than that the server failed.
            return $this->json(A2a::error($id, A2a::INTERNAL_ERROR, A2a::INTERNAL_TEXT));
        }
    }

    /**
     * @return array<string, mixed> the canonical task
     */
    private function send(A2aCall $call, ServerRequestInterface $request): array
    {
        $message = $call->message ?? throw new \LogicException('A SendMessage has a message.');
        $taskId = $message['taskId'] ?? null;
        $x402 = null;
        if (null === $taskId) {
            $taskId = A2a::newId();
            $contextId = $message['contextId'] ?? A2a::newId();
        } else {
            $record = $this->record($call, $taskId);
            $task = $record['task'];
            $contextId = $task['contextId'];
            if (isset($message['contextId']) && $message['contextId'] !== $contextId) {
                throw new A2aError('Invalid params', A2a::INVALID_PARAMS, $call->id);
            }
            if (\in_array($task['status']['state'], A2a::TERMINAL, true)) {
                throw new A2aError('Unsupported operation', A2a::UNSUPPORTED_OPERATION, $call->id);
            }
            $x402 = $record['x402'] ?? null;
            // A task for sale runs when the middleware says it was paid, and only that one.
            if (null !== $x402 && $request->getAttribute(A2a::PAID) !== $taskId) {
                throw new A2aError('Unsupported operation', A2a::UNSUPPORTED_OPERATION, $call->id);
            }
        }
        try {
            $answer = $this->executor->execute($message, $taskId, $contextId);
            $state = $answer['state'] ?? null;
            if (!\is_string($state) || !\in_array($state, A2a::STATES, true)) {
                throw new A2aError(A2a::INTERNAL_TEXT, A2a::INTERNAL_ERROR);
            }
            $parts = A2a::canonicalParts($answer['parts'] ?? null);
            $artifacts = A2a::canonicalArtifacts($answer['artifacts'] ?? null);
        } catch (\Throwable $e) {
            // Whatever the executor did wrong, the buyer gets a failed task with a fixed text (see FAILED_TEXT); the
            // exception goes to the log by its class, never by its message, which may hold what the buyer wrote.
            $this->logger?->error('An A2A executor failed or answered badly.', ['exception' => $e::class]);
            $state = A2a::FAILED;
            $parts = [['text' => self::FAILED_TEXT]];
            $artifacts = [];
        }
        $task = [
            'id' => $taskId,
            'contextId' => $contextId,
            'status' => ['state' => $state, 'message' => A2a::agentMessage($taskId, $contextId, $parts), 'timestamp' => A2a::timestamp(Clock::now($this->clock))],
        ] + ([] === $artifacts ? [] : ['artifacts' => $artifacts]);
        // A task for sale is kept by the middleware, with its receipt, once it is charged.
        if (null === $x402) {
            $this->tasks->put($taskId, ['task' => $task], $this->ttl);
        }

        return $task;
    }

    /**
     * @return array<string, mixed> the canonical task
     */
    private function get(A2aCall $call): array
    {
        return $this->record($call, $call->params['id'])['task'];
    }

    /**
     * @return array<string, mixed> the canonical task
     */
    private function cancel(A2aCall $call): array
    {
        $record = $this->record($call, $call->params['id']);
        $task = $record['task'];
        if (\in_array($task['status']['state'], A2a::TERMINAL, true)) {
            throw new A2aError('Task cannot be canceled', A2a::TASK_NOT_CANCELABLE, $call->id);
        }
        $task['status'] = ['state' => A2a::CANCELED, 'timestamp' => A2a::timestamp(Clock::now($this->clock))];
        $this->tasks->put($task['id'], ['task' => $task] + array_intersect_key($record, ['x402' => 1]), $this->ttl);

        return $task;
    }

    /**
     * The stored record of a task, or TASK_NOT_FOUND: also for a record that is not what this server writes.
     *
     * @return array<string, mixed>
     */
    private function record(A2aCall $call, string $taskId): array
    {
        $record = $this->tasks->get($taskId);
        $task = $record['task'] ?? null;
        if (!\is_array($task) || !\is_string($task['id'] ?? null) || !\is_string($task['contextId'] ?? null) || !\is_string($task['status']['state'] ?? null)) {
            throw new A2aError('Task not found', A2a::TASK_NOT_FOUND, $call->id);
        }

        return $record;
    }

    private function json(array $body): ResponseInterface
    {
        return $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
    }
}
