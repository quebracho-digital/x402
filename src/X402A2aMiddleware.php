<?php

declare(strict_types=1);

namespace Quebracho\X402;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Charges for A2A messages with the x402 extension (a2a-x402 spec v0.2, standalone flow), on A2A 0.3 and 1.0.
 *
 * 1. A priced message gets a task in `input-required` with x402.payment.required; nothing runs. The task keeps
 *    what was offered for it and the buyer's original message (A2aTaskStore, TTL seconds).
 * 2. The buyer answers on that task with x402.payment.payload. The payment is checked against what was offered
 *    for that task, never the buyer's copy nor today's price, and the buyer's original message is what runs
 *    (A2aServer, marked with A2a::PAID). A completed task carries the receipt in x402.payment.receipts; a failed
 *    payment gets the same task back with x402.payment.error and a failed receipt.
 *
 * Settling works as in X402McpMiddleware: after the executor answers COMPLETED (default), or before it when the
 * offer says `extra.paymentFlow = upfront`. Only a COMPLETED task is charged. A payment buys one task: the same
 * payment on the same task again gets the stored answer; on another task it is a duplicate nonce. The ledger is
 * required: without it a retry could not be told from a second payment.
 *
 * The answer of a completed task stays in the ledger for at most Settlement::TTL seconds (to replay it) and in
 * the task store for $keep seconds (for GetTask). Anything else the middleware does not recognize goes to the
 * handler unchanged.
 *
 * A cancel holds the task's claim (TASK_CLAIM) for at most CANCEL_CLAIM_TTL seconds and releases it when done.
 * The server's cancel must finish within that time: PaymentLedger::release is not compare-and-delete, so a
 * cancel that outlives its claim could release the claim of a payment that took the task meanwhile.
 *
 * A paid run holds the same claim for at least RUN_CLAIM_TTL seconds, even if the signature's validity ends
 * sooner. A skill must finish within it: one that outlives its claim lets a second payment take the task.
 */
final class X402A2aMiddleware implements MiddlewareInterface
{
    /** How long an offer lives, in seconds: the buyer has this long to pay the task. */
    public const int TTL = 900;
    /** The JSON-RPC code of a paused seller. */
    public const int PAUSED = -32000;
    /** The reason of an answer the ledger or the task store could not back. */
    public const string LEDGER_UNAVAILABLE = 'ledger_unavailable';
    /** The reason a refused `validate` reports in the error's data. */
    public const string INVALID_PARAMS = 'invalid_params';
    public const string OFFER_TEXT = 'Payment is required to use this skill.';
    public const string REJECTED_TEXT = 'The payment was rejected.';
    public const string PAID_TEXT = 'The payment was completed.';
    public const string FAILED_TEXT = 'The payment failed.';
    /** The key of a task's `x402` record that says an upfront payment moved, or is moving, money and the task is not delivered yet. */
    public const string CHARGED = 'charged';
    /** The ledger key prefix of the claim that lets one payment at a time work on a task. */
    public const string TASK_CLAIM = 'a2a_task:';
    /** Seconds the task claim of a cancel is held at most; above any request timeout, see the class docblock. */
    public const int CANCEL_CLAIM_TTL = Settlement::TTL;
    /** Seconds the task claim of a paid run is held at least, whatever the signature's validity left; a skill must finish within it. */
    public const int RUN_CLAIM_TTL = Settlement::TTL;

    /** Our reasons, as the a2a-x402 spec names its errors (x402.payment.error). Any other reason is sent in capitals. */
    public const array ERRORS = [
        'invalid_exact_evm_payload_signature' => 'INVALID_SIGNATURE',
        'invalid_exact_svm_payload_signature' => 'INVALID_SIGNATURE',
        'invalid_exact_casper_payload_signature' => 'INVALID_SIGNATURE',
        'invalid_exact_concordium_signature' => 'INVALID_SIGNATURE',
        'invalid_exact_concordium_payload_signature' => 'INVALID_SIGNATURE',
        'invalid_signature' => 'INVALID_SIGNATURE',
        'invalid_exact_evm_payload_authorization_valid_before' => 'EXPIRED_PAYMENT',
        'invalid_exact_casper_payload_authorization_valid_before' => 'EXPIRED_PAYMENT',
        'invalid_exact_concordium_payload_expiry' => 'EXPIRED_PAYMENT',
        'already_settled' => 'DUPLICATE_NONCE',
        'duplicate_settlement' => 'DUPLICATE_NONCE',
        'invalid_network' => 'NETWORK_MISMATCH',
        'invalid_exact_evm_payload_authorization_value_mismatch' => 'INVALID_AMOUNT',
        'invalid_exact_evm_payload_authorization_value' => 'INVALID_AMOUNT',
        'invalid_exact_svm_payload_amount_insufficient' => 'INVALID_AMOUNT',
        'invalid_exact_concordium_payload_amount_mismatch' => 'INVALID_AMOUNT',
        'insufficient_funds' => 'INSUFFICIENT_FUNDS',
        'unexpected_settle_error' => 'SETTLEMENT_FAILED',
        'invalid_settle_response' => 'SETTLEMENT_FAILED',
    ];

    private readonly \Closure $settle;
    private readonly ?\Closure $verify;

    /**
     * @param Scheme[]                     $schemes
     *                                               The schemes this seller verifies, one per chain family
     * @param \Closure                     $price
     *                                               fn(array $message): ?array — the `accepts` list for this (canonical) message,
     *                                               or NULL when it is free. Asked once, when the task is offered
     * @param A2aTaskStore                 $tasks    The store A2aServer reads too: the offered task lives there
     * @param PaymentLedger                $ledger   Keeps each payment's outcome: a retry gets the stored answer
     * @param \Closure|Facilitator         $settle
     *                                               A Facilitator (it settles, and verifies online too unless $verify is given), or a closure:
     *                                               fn(array $payment, array $req): array — a facilitator's settle result.
     *                                               Settlement::mock() is mock mode, never implicit: nothing moves
     * @param ClockInterface|\Closure|null $clock    Returns the current Unix time, for timestamps and deadlines; NULL: the system clock
     * @param ?EventDispatcherInterface    $events   Dispatches an AddressCheck on the payer, PaymentIntent, PaymentOutcome and PaymentFault; NULL: none
     * @param ?\Closure                    $verify
     *                                               fn(array $payment, array $req): ?string — online check before the claim, as in X402McpMiddleware
     * @param ?\Closure                    $resource
     *                                               fn(array $message): array — the PaymentRequired's resource (url, description, mimeType);
     *                                               default: the request's URL
     * @param ?\Closure                    $validate
     *                                               fn(array $message): ?string — why this message cannot be sold, or NULL. Runs before anything
     *                                               is offered or stored: a reason is a JSON-RPC -32602 error
     * @param ?\Closure                    $payer
     *                                               fn(array $message, string $payer): ?string — once the signature proved who pays, why this
     *                                               payer cannot buy this message, or NULL; before the claim
     * @param ?\Closure                    $duration
     *                                               fn(array $message): int — worst-case seconds from the claim until the settle is sent; a
     *                                               signature that expires sooner is refused before the claim. 0 or NULL: no check
     * @param ?\Closure                    $lookup
     *                                               fn(array $state, array $payment, array $req): ?array — asks the chain about a 'pending'
     *                                               payment, as in X402Middleware
     * @param ?OfacSdn                     $ofac     OFAC's SDN list, asked first about every address; NULL: the one shipped with the library
     * @param ?Stop                        $stop     While its file exists the seller answers payments_paused (JSON-RPC -32000) before offering or charging anything new
     * @param int                          $keep     Seconds a paid or rejected task is kept for GetTask, at least 1
     */
    public function __construct(
        private readonly array $schemes,
        private readonly \Closure $price,
        private readonly A2aTaskStore $tasks,
        private readonly PaymentLedger $ledger,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        \Closure|Facilitator $settle,
        private readonly ClockInterface|\Closure|null $clock = null,
        private readonly ?EventDispatcherInterface $events = null,
        ?\Closure $verify = null,
        private readonly ?\Closure $resource = null,
        private readonly ?\Closure $validate = null,
        private readonly ?\Closure $payer = null,
        private readonly ?\Closure $duration = null,
        private readonly ?\Closure $lookup = null,
        private readonly ?OfacSdn $ofac = null,
        private readonly ?Stop $stop = null,
        private readonly int $keep = A2aServer::TTL,
    ) {
        if ($keep < 1) {
            throw new \InvalidArgumentException('A paid task is kept at least one second.');
        }
        $this->settle = Settlement::settler($settle);
        // A facilitator given whole also verifies online, unless the caller passed its own check.
        $this->verify = $verify ?? ($settle instanceof Facilitator ? Settlement::verifier($settle) : null);
    }

    /**
     * Our reason for a failed payment, as the spec's error code.
     */
    public static function code(string $reason): string
    {
        return self::ERRORS[$reason] ?? strtoupper($reason);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ('POST' !== $request->getMethod()) {
            return $handler->handle($request);
        }
        try {
            $call = A2a::parse($request);
        } catch (A2aError) {
            // Nothing here is for sale, and the server answers the same error to the caller.
            return $handler->handle($request);
        }
        if (A2a::CANCEL_TASK === $call->method) {
            return $this->cancel($call, $request, $handler);
        }
        if (A2a::SEND_MESSAGE !== $call->method) {
            return $handler->handle($request);
        }
        try {
            return $this->send($call, $request, $handler);
        } catch (A2aError $e) {
            return $this->json(A2a::error($e->id ?? $call->id, $e->getCode(), $e->getMessage(), $e->data));
        } catch (LedgerUnavailableException) {
            // Before anything was charged: the store is down, so nothing is offered or paid.
            return $this->json(A2a::error($call->id, A2a::INTERNAL_ERROR, A2a::INTERNAL_TEXT, ['reason' => self::LEDGER_UNAVAILABLE]));
        }
    }

    private function send(A2aCall $call, ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $message = $call->message ?? throw new \LogicException('A SendMessage has a message.');
        $status = A2a::paymentStatus($message);
        $taskId = $message['taskId'] ?? null;
        if (null === $taskId) {
            return $this->offer($call, $request, $handler, $message);
        }
        $record = $this->tasks->get($taskId);
        $task = $record['task'] ?? null;
        if (!\is_array($task) || !\is_string($task['contextId'] ?? null) || !\is_string($task['status']['state'] ?? null)) {
            throw new A2aError('Task not found', A2a::TASK_NOT_FOUND, $call->id);
        }
        if (!\is_array($record['x402'] ?? null)) {
            // Not a task for sale. A priced message starts a new task, it never rides on an open free one.
            if (null !== ($this->price)($message)) {
                throw $this->unsupported($call);
            }

            return $handler->handle($request);
        }
        if (!A2a::activated($request)) {
            throw $this->extensionRequired($call);
        }
        if (isset($message['contextId']) && $message['contextId'] !== $task['contextId']) {
            throw new A2aError('Invalid params', A2a::INVALID_PARAMS, $call->id);
        }
        $terminal = \in_array($task['status']['state'], A2a::TERMINAL, true);
        if (null === $status) {
            // A message on a task for sale that pays nothing: the offer again, never a run.
            return $terminal ? throw $this->unsupported($call) : $this->result($call, $task);
        }
        if ($terminal) {
            // A finished task takes no payment; only the one that finished it may be asked for its answer again.
            return A2a::PAYMENT_SUBMITTED === $status ? $this->pay($call, $request, $handler, $record) : throw $this->unsupported($call);
        }

        return A2a::PAYMENT_REJECTED === $status ? $this->reject($call, $record) : $this->pay($call, $request, $handler, $record);
    }

    /**
     * The cancel of a task for sale runs holding the task's claim: no payment works on the task meanwhile, and none
     * was working when it started. A task whose upfront payment moved money (or is moving it) and was not delivered
     * cannot be canceled: the retry of that payment delivers it. The server does not know about payments.
     */
    private function cancel(A2aCall $call, ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $claim = null;
        try {
            $record = $this->tasks->get($call->params['id']);
            if (!\is_array($record) || !\is_array($record['x402'] ?? null)) {
                return $handler->handle($request);
            }
            $key = self::TASK_CLAIM.$call->params['id'];
            if (!$this->ledger->claim($key, self::CANCEL_CLAIM_TTL)) {
                throw new A2aError('Task cannot be canceled', A2a::TASK_NOT_CANCELABLE, $call->id);
            }
            $claim = $key;
            // Read again under the claim: a payment may have marked the task since.
            $record = $this->tasks->get($call->params['id']);
            $state = $record['task']['status']['state'] ?? null;
            if (\is_array($record) && true === ($record['x402'][self::CHARGED] ?? null) && \is_string($state) && !\in_array($state, A2a::TERMINAL, true)) {
                throw new A2aError('Task cannot be canceled', A2a::TASK_NOT_CANCELABLE, $call->id);
            }

            return $handler->handle($request);
        } catch (A2aError $e) {
            return $this->json(A2a::error($e->id ?? $call->id, $e->getCode(), $e->getMessage(), $e->data));
        } catch (LedgerUnavailableException) {
            return $this->json(A2a::error($call->id, A2a::INTERNAL_ERROR, A2a::INTERNAL_TEXT, ['reason' => self::LEDGER_UNAVAILABLE]));
        } finally {
            if (null !== $claim) {
                try {
                    $this->ledger->release($claim);
                } catch (\Throwable) {
                    // Left to its short TTL.
                }
            }
        }
    }

    /**
     * A new message: free, passed on; priced, a task that asks for payment.
     *
     * @param array<string, mixed> $message
     */
    private function offer(A2aCall $call, ServerRequestInterface $request, RequestHandlerInterface $handler, array $message): ResponseInterface
    {
        $accepts = ($this->price)($message);
        if (null === $accepts) {
            return $handler->handle($request);
        }
        if (!A2a::activated($request)) {
            throw $this->extensionRequired($call);
        }
        // Before anything is offered or stored: a message that cannot be sold costs nothing.
        $invalid = null !== $this->validate ? ($this->validate)($message) : null;
        if (null !== $invalid) {
            throw new A2aError($invalid, A2a::INVALID_PARAMS, $call->id, ['reason' => self::INVALID_PARAMS]);
        }
        if ($this->stop?->engaged()) {
            return $this->paused($call->id);
        }
        $accepts = array_values($accepts);
        $resource = null !== $this->resource ? ($this->resource)($message) : ['url' => (string) $request->getUri()->withUserInfo('')->withQuery('')->withFragment('')];
        $taskId = A2a::newId();
        $contextId = $message['contextId'] ?? A2a::newId();
        $required = ['x402Version' => 2, 'resource' => $resource, 'accepts' => $accepts];
        $task = $this->open($taskId, $contextId, self::OFFER_TEXT, [A2a::STATUS => A2a::PAYMENT_REQUIRED, A2a::REQUIRED => $required]);
        $until = $this->now() + self::TTL;
        $this->tasks->put($taskId, ['task' => $task, 'x402' => ['accepts' => $accepts, 'message' => $message, 'until' => $until]], self::TTL);

        return $this->result($call, $task);
    }

    /**
     * The buyer turned the offer down: the task ends, nothing was charged.
     *
     * @param array<string, mixed> $record
     */
    private function reject(A2aCall $call, array $record): ResponseInterface
    {
        $task = $record['task'];
        $task['status'] = [
            'state' => A2a::REJECTED,
            'message' => A2a::agentMessage($task['id'], $task['contextId'], [['text' => self::REJECTED_TEXT]], [A2a::STATUS => A2a::PAYMENT_REJECTED]),
            'timestamp' => A2a::timestamp($this->now()),
        ];
        $this->tasks->put($task['id'], ['task' => $task, 'x402' => array_diff_key($record['x402'], ['message' => 1])], $this->keep);

        return $this->result($call, $task);
    }

    /**
     * The buyer's payment on a task for sale: check it against what was offered, run the original request, settle.
     *
     * @param array<string, mixed> $record
     */
    private function pay(A2aCall $call, ServerRequestInterface $request, RequestHandlerInterface $handler, array $record): ResponseInterface
    {
        $message = $call->message ?? throw new \LogicException('A SendMessage has a message.');
        $task = $record['task'];
        $taskId = $task['id'];
        $x402 = $record['x402'];
        $accepts = $x402['accepts'] ?? null;
        if (!\is_array($accepts) || [] === $accepts || !array_is_list($accepts)) {
            throw new A2aError(A2a::INTERNAL_TEXT, A2a::INTERNAL_ERROR, $call->id);
        }
        $terminal = \in_array($task['status']['state'], A2a::TERMINAL, true);
        $original = \is_array($x402['message'] ?? null) ? $x402['message'] : null;
        if (!$terminal && null === $original) {
            throw new A2aError(A2a::INTERNAL_TEXT, A2a::INTERNAL_ERROR, $call->id);
        }
        $payment = A2a::payment($message) ?? throw new A2aError('Invalid params', A2a::INVALID_PARAMS, $call->id);
        // The offer the buyer says it took, among the ones made for this task: never its own copy.
        $req = Settlement::offer($accepts, $payment['accepted'] ?? null, $this->schemes);
        if (null === $req) {
            return $terminal ? throw $this->unsupported($call) : $this->failure($call, $record, $request, 'invalid_payment_requirements');
        }
        $payer = null !== $this->payer && null !== $original ? fn (string $from): ?string => ($this->payer)($original, $from) : null;
        $duration = null !== $this->duration && null !== $original ? ($this->duration)($original) : 0;
        $sale = $this->sale($payment, $req, $payer, $duration);
        $claim = null;
        try {
            $run = null;
            $reason = null;
            try {
                $stored = $sale->stored($this->ledger, $this->lookup);
                // A stored answer belongs to the task it was bought for: one payment, one task.
                $own = $stored['state'] ?? $stored['run'] ?? null;
                if (null !== $own && ($own['task'] ?? null) !== $taskId) {
                    $stored = ['refuse' => 'already_settled'];
                }
                if (isset($stored['refuse'])) {
                    return $terminal ? throw $this->unsupported($call) : $this->failure($call, $record, $request, $stored['refuse']);
                }
                if (isset($stored['state'])) {
                    return $this->replay($call, $stored['state']);
                }
                if ($terminal) {
                    throw $this->unsupported($call);
                }
                $run = $stored['run'] ?? null;
                // Charged upfront and not delivered: only the replay of the payment that charged it may run.
                if (null === $run && true === ($x402[self::CHARGED] ?? null)) {
                    return $this->failure($call, $record, $request, 'in_progress');
                }
                // Stopped by hand: nothing new is verified, claimed, run or charged. A payment the ledger holds is delivered.
                if (null === $run && $this->stop?->engaged()) {
                    return $this->paused($call->id);
                }
                $reason = null === $run ? $sale->admit() : null;
            } catch (LedgerUnavailableException) {
                // Before the executor: nothing charged, nothing run.
                return $this->failure($call, $record, $request, self::LEDGER_UNAVAILABLE);
            }
            if (null !== $reason) {
                return $this->failure($call, $record, $request, $reason);
            }
            if (null === $run) {
                // One payment at a time works on a task: a second, fresh payment waits (nothing charged for it).
                try {
                    $claim = self::TASK_CLAIM.$taskId;
                    if (!$this->ledger->claim($claim, max(self::RUN_CLAIM_TTL, Settlement::ttl($payment, [], $this->schemes)))) {
                        $claim = null;
                        $sale->abandon(null);

                        return $this->failure($call, $record, $request, 'in_progress');
                    }
                } catch (LedgerUnavailableException) {
                    $claim = null;
                    $sale->abandon(null);

                    return $this->failure($call, $record, $request, self::LEDGER_UNAVAILABLE);
                }
            }

            return $this->charge($call, $request, $handler, $record, $original, $sale, $run);
        } finally {
            // After the outcome is written, whatever it was: the next retry finds it.
            $sale->endRun();
            if (null !== $claim) {
                // Nothing was charged: the task is free for the next payment. Money moved: the claim stays, as long as the state.
                try {
                    $state = $this->movedState($sale);
                    if (null === $state) {
                        $this->ledger->release($claim);
                    } else {
                        $this->ledger->put($claim, ['task' => $taskId], $this->stateTtl($payment, $state));
                    }
                } catch (\Throwable) {
                    // Left to its TTL: a second payment waits (in_progress), none runs twice.
                }
            }
        }
    }

    /**
     * The state the ledger holds for this payment beyond its bare claim (it settled, or may have): then the task
     * claim stays. NULL: nothing moved. A ledger that cannot answer counts as moved, with an unknown state
     * (fail closed).
     *
     * @return ?array<string, mixed>
     */
    private function movedState(Sale $sale): ?array
    {
        try {
            $state = $this->ledger->get($sale->key());
        } catch (\Throwable) {
            return [];
        }

        return null !== $state && 'claimed' !== ($state['status'] ?? null) ? $state : null;
    }

    /**
     * How long the task claim outlives the payment: as long as the state stored for it, which for a charge not
     * yet delivered is at least the task's own keep.
     *
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $state
     */
    private function stateTtl(array $payment, array $state): int
    {
        $ttl = Settlement::ttl($payment, $state, $this->schemes);

        if ([] === $state) {
            return max($this->keep, Settlement::TTL);
        }

        return $this->undelivered($state) ? max($ttl, $this->keep) : $ttl;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function undelivered(array $state): bool
    {
        return false === ($state['handler_ran'] ?? null) && 'settled' === ($state['status'] ?? null);
    }

    /**
     * Settles and runs an admitted payment, or runs an upfront one already charged ($run, its run claim held).
     *
     * @param array<string, mixed>  $record
     * @param array<string, mixed>  $original the buyer's first message
     * @param ?array<string, mixed> $run
     */
    private function charge(A2aCall $call, ServerRequestInterface $request, RequestHandlerInterface $handler, array $record, array $original, Sale $sale, ?array $run): ResponseInterface
    {
        $task = $record['task'];
        $taskId = $task['id'];
        $receipt = $run['receipt'] ?? null;
        if (null === $run && $sale->upfront()) {
            // The intention is stored before the money can move: if the store refuses it, nothing is sent.
            if (!$sale->intend($this->ledger, ['status' => 'settling', 'task' => $taskId])) {
                $sale->abandon(null);

                return $this->failure($call, $record, $request, self::LEDGER_UNAVAILABLE);
            }
            // Switched on since the check in pay(): nothing was sent yet, so nothing is.
            if ($this->stop?->engaged()) {
                $sale->abandon(null);

                return $this->paused($call->id);
            }
            // The mark first: the task cannot be canceled, nor take another payment, while the money moves or
            // after it moved, until the retry of this payment delivers it. Not written, nothing is sent.
            try {
                $this->tasks->put($taskId, ['task' => $task, 'x402' => [self::CHARGED => true] + $record['x402']], $this->keep);
            } catch (\Throwable) {
                $sale->abandon(null);

                return $this->failure($call, $record, $request, self::LEDGER_UNAVAILABLE);
            }
            // Money first; once it moved, the receipt goes with whatever the executor answers.
            $receipt = $sale->settle();
            $this->record($sale, $receipt, null, $taskId, false);
            if (true !== $receipt['success']) {
                if (!$sale->held()) {
                    // Nothing moved: the task is as it was offered. If this write fails the mark stays until the task expires.
                    try {
                        $until = \is_int($record['x402']['until'] ?? null) ? $record['x402']['until'] - $this->now() : self::TTL;
                        $this->tasks->put($taskId, ['task' => $task, 'x402' => array_diff_key($record['x402'], [self::CHARGED => 1])], max(1, $until));
                    } catch (\Throwable $e) {
                        $sale->fault(PaymentFault::RECORD, $e);
                    }
                }

                return $this->failure($call, $record, $request, $receipt['errorReason'], $receipt);
            }
        }
        if (null !== $receipt && !$sale->intend($this->ledger, ['status' => 'handling', 'receipt' => $receipt, 'handler_ran' => true, 'task' => $taskId])) {
            // Charged, the executor did not run: a retry runs it (the stored state still says so).
            $sale->ran(503);

            return $this->failure($call, $record, $request, self::LEDGER_UNAVAILABLE, $receipt);
        }
        try {
            $response = $handler->handle($this->forward($request, $call, $original, $task));
        } catch (\Throwable $e) {
            if (null === $receipt) {
                $sale->abandon(null);
            } else {
                // Paid and the executor failed: stays 'settled' with handler_ran false, so a retry runs it again.
                $this->record($sale, $receipt, null, $taskId, false);
                $sale->ran(500);
            }
            throw $e;
        }
        $status = $response->getStatusCode();
        $answer = 200 === $status ? $this->read($response, $call->id, $taskId) : [];
        if (!isset($answer['task']) && null === $receipt) {
            // Nothing to charge for: the handler's own refusal goes back as it is, anything else is an internal error.
            $sale->abandon($status);

            return 200 === $status && !isset($answer['pass']) ? $this->json(A2a::error($call->id, A2a::INTERNAL_ERROR, A2a::INTERNAL_TEXT)) : $response;
        }
        // Charged upfront and the answer is none we can read: the buyer still gets the receipt, with a failed task.
        $answered = $answer['task'] ?? $this->failed($task);
        $delivered = isset($answer['task']) && A2a::COMPLETED === $answered['status']['state'];
        if (!$delivered) {
            if (null === $receipt) {
                // Nothing delivered, nothing charged: the payment is good again, and the task still waits for it.
                $sale->abandon(200);
            } else {
                // Upfront, charged: the executor failed after the money moved (PaymentOutcome failed_after_settle).
                $sale->ran(500);
                $this->record($sale, $receipt, null, $taskId, false);
            }

            return $this->reply($call, $this->paid($answered, null === $receipt ? A2a::PAYMENT_FAILED : A2a::PAYMENT_COMPLETED, null === $receipt ? [] : [$receipt]), $response);
        }
        if (null === $receipt) {
            if ($this->stop?->engaged()) {
                // Switched on while the executor ran: nothing charged, its answer is withheld.
                $sale->abandon(200);

                return $this->paused($call->id);
            }
            if (!$sale->intend($this->ledger, ['status' => 'settling', 'task' => $taskId])) {
                // Refused before the settle: nothing charged, the answer is withheld.
                $sale->abandon(200);

                return $this->failure($call, $record, $request, self::LEDGER_UNAVAILABLE);
            }
            $receipt = $sale->settle(200);
            if (true !== $receipt['success']) {
                // Settled nothing: the result is withheld, the task still waits for a payment. A claim kept is recorded as pending.
                $this->record($sale, $receipt, null, $taskId, false);

                return $this->failure($call, $record, $request, $receipt['errorReason'], $receipt);
            }
        }
        $final = $this->paid($answered, A2a::PAYMENT_COMPLETED, [$receipt]);
        $reply = $this->reply($call, $final, $response);
        // The money moved: whatever fails from here is reported (PaymentFault), the buyer still gets its answer.
        try {
            $this->tasks->put($taskId, ['task' => $final, 'x402' => array_diff_key($record['x402'], ['message' => 1, self::CHARGED => 1])], $this->keep);
        } catch (\Throwable $e) {
            $sale->fault(PaymentFault::RECORD, $e);
        }
        $this->record($sale, $receipt, $reply, $taskId, true);

        return $reply;
    }

    /**
     * The request the server runs: the buyer's original message on its task, marked as paid.
     *
     * @param array<string, mixed> $original
     * @param array<string, mixed> $task
     */
    private function forward(ServerRequestInterface $request, A2aCall $call, array $original, array $task): ServerRequestInterface
    {
        $message = A2a::message(array_replace($original, ['taskId' => $task['id'], 'contextId' => $task['contextId']]), $call->version);
        $body = json_encode(['jsonrpc' => '2.0', 'id' => $call->id, 'method' => A2a::SEND_MESSAGE_WIRE[$call->version], 'params' => ['message' => $message]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $request->withBody($this->streams->createStream($body))->withoutHeader('Content-Length')->withAttribute(A2a::PAID, $task['id']);
    }

    /**
     * The task a handler answered with: ['task' => canonical], ['pass' => true] for its own JSON-RPC error, or []
     * for anything else (not JSON, not a task, another task, a stream we cannot read).
     *
     * @return array{task?: array<string, mixed>, pass?: true}
     */
    private function read(ResponseInterface $response, int|string $id, string $taskId): array
    {
        $body = $response->getBody();
        if (!$body->isSeekable()) {
            return [];
        }
        $out = json_decode((string) $body, true);
        $body->rewind();
        if (!\is_array($out) || ($out['id'] ?? null) !== $id) {
            return [];
        }
        if (array_key_exists('error', $out)) {
            return ['pass' => true];
        }
        if (!\is_array($out['result'] ?? null)) {
            return [];
        }
        try {
            $task = A2a::readTask($out['result']);
        } catch (A2aError) {
            // Not a task of A2A 0.3 or 1.0: nothing we can charge for, and nothing we repeat.
            return [];
        }

        return $task['id'] === $taskId ? ['task' => $task] : [];
    }

    /**
     * The stored answer of a payment, for this call's id and version.
     *
     * @param array<string, mixed> $state
     */
    private function replay(A2aCall $call, array $state): ResponseInterface
    {
        $stored = json_decode((string) Settlement::restore($state['response'], $this->responses, $this->streams)->getBody(), true);
        if (!\is_array($stored) || !\is_array($stored['result'] ?? null)) {
            throw new A2aError(A2a::INTERNAL_TEXT, A2a::INTERNAL_ERROR, $call->id);
        }

        return $this->result($call, A2a::readTask($stored['result']));
    }

    /**
     * The task's status message with the payment's metadata put in, ours over whatever the handler wrote.
     *
     * @param array<string, mixed>       $task
     * @param list<array<string, mixed>> $receipts
     *
     * @return array<string, mixed>
     */
    private function paid(array $task, string $status, array $receipts): array
    {
        $message = \is_array($task['status']['message'] ?? null) ? $task['status']['message'] : A2a::agentMessage($task['id'], $task['contextId'], [['text' => self::PAID_TEXT]]);
        $metadata = \is_array($message['metadata'] ?? null) ? $message['metadata'] : [];
        // A handler must not plant its own receipt, status or error.
        unset($metadata[A2a::REQUIRED], $metadata[A2a::ERROR]);
        $message['metadata'] = [A2a::STATUS => $status, A2a::RECEIPTS => $receipts] + $metadata;
        $task['status']['message'] = $message;

        return $task;
    }

    /**
     * The task for an answer that could not be read, once the money moved.
     *
     * @param array<string, mixed> $task
     *
     * @return array<string, mixed>
     */
    private function failed(array $task): array
    {
        return [
            'id' => $task['id'],
            'contextId' => $task['contextId'],
            'status' => ['state' => A2a::FAILED, 'message' => A2a::agentMessage($task['id'], $task['contextId'], [['text' => A2aServer::FAILED_TEXT]]), 'timestamp' => A2a::timestamp($this->now())],
        ];
    }

    /**
     * The task asks for payment (again): input-required, with a payment-failed status, the offer, and the failed
     * receipt. The stored task is not changed: the offer stands until it expires.
     *
     * @param array<string, mixed>  $record
     * @param ?array<string, mixed> $receipt a settle's receipt; NULL: a failed one is made from $reason
     */
    private function failure(A2aCall $call, array $record, ServerRequestInterface $request, string $reason, ?array $receipt = null): ResponseInterface
    {
        $task = $record['task'];
        $accepts = $record['x402']['accepts'];
        $receipt ??= ['success' => false, 'errorReason' => $reason, 'transaction' => '', 'network' => (string) ($accepts[0]['network'] ?? '')];
        $offered = $task['status']['message']['metadata'][A2a::REQUIRED] ?? null;
        $resource = \is_array($offered) && \is_array($offered['resource'] ?? null) ? $offered['resource'] : ['url' => (string) $request->getUri()->withUserInfo('')->withQuery('')->withFragment('')];
        $required = ['x402Version' => 2, 'error' => $reason, 'resource' => $resource, 'accepts' => $accepts];
        $open = $this->open($task['id'], $task['contextId'], true === $receipt['success'] ? self::PAID_TEXT : self::FAILED_TEXT, [
            A2a::STATUS => true === $receipt['success'] ? A2a::PAYMENT_COMPLETED : A2a::PAYMENT_FAILED,
            A2a::REQUIRED => $required,
            A2a::RECEIPTS => [$receipt],
            A2a::ERROR => self::code($reason),
        ]);

        return $this->result($call, $open);
    }

    /**
     * A task that waits for the buyer: input-required, with an agent message that carries $metadata.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private function open(string $taskId, string $contextId, string $text, array $metadata): array
    {
        return [
            'id' => $taskId,
            'contextId' => $contextId,
            'status' => [
                'state' => A2a::INPUT_REQUIRED,
                'message' => A2a::agentMessage($taskId, $contextId, [['text' => $text]], $metadata),
                'timestamp' => A2a::timestamp($this->now()),
            ],
        ];
    }

    private function sale(array $payment, array $req, ?\Closure $payer, int $duration): Sale
    {
        $ledger = $this->ledger;
        $ttl = Settlement::ttl($payment, [], $this->schemes);

        return new Sale($this->schemes, fn (string $key): bool => $ledger->claim($key, $ttl), $this->settle, $this->events, $this->verify, fn (string $key) => $ledger->release($key), $payment, $req, $payer, $duration, ofac: $this->ofac);
    }

    /**
     * Stores what happened: a settled payment (with the answer, if any), or a pending one whose claim was kept.
     * $taskId is the task the payment bought: a replay on another task is a duplicate.
     */
    private function record(Sale $sale, ?array $receipt, ?ResponseInterface $response, string $taskId, bool $handlerRan): void
    {
        // A null receipt (nothing settled) is never stored: the state written before the settle stands.
        if (null === $receipt) {
            return;
        }
        $mark = $handlerRan ? [] : ['handler_ran' => false];
        // Any exception, not only LedgerUnavailableException: the money already moved (see X402McpMiddleware::record).
        try {
            if (true === $receipt['success']) {
                $sale->remember($this->ledger, ['status' => 'settled', 'receipt' => $receipt, 'task' => $taskId] + $mark, $response, $handlerRan ? 0 : $this->keep);
            } elseif ($sale->held()) {
                $sale->remember($this->ledger, ['status' => 'pending', 'receipt' => $receipt, 'task' => $taskId] + $mark, $response);
            }
        } catch (\Throwable $e) {
            // The settle's PaymentOutcome already went out; the lost state is a PaymentFault (record): a person looks.
            $sale->fault(PaymentFault::RECORD, $e);
        }
    }

    /**
     * The answer to the call: the task in the caller's version. Over $base (the handler's own response, headers
     * and all) when there is one.
     *
     * @param array<string, mixed> $task
     */
    private function reply(A2aCall $call, array $task, ResponseInterface $base): ResponseInterface
    {
        $body = json_encode(A2a::result($call->id, A2a::task($task, $call->version)), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $base->withHeader('Content-Type', 'application/json')->withoutHeader('Content-Length')->withBody($this->streams->createStream($body));
    }

    /**
     * @param array<string, mixed> $task
     */
    private function result(A2aCall $call, array $task): ResponseInterface
    {
        return $this->json(A2a::result($call->id, A2a::task($task, $call->version)));
    }

    private function extensionRequired(A2aCall $call): A2aError
    {
        return new A2aError('Extension required', A2a::EXTENSION_REQUIRED, $call->id, ['extensions' => A2a::EXTENSIONS]);
    }

    private function unsupported(A2aCall $call): A2aError
    {
        return new A2aError('Unsupported operation', A2a::UNSUPPORTED_OPERATION, $call->id);
    }

    private function paused(int|string $id): ResponseInterface
    {
        return $this->json(A2a::error($id, self::PAUSED, 'Payments are paused', ['reason' => Stop::REASON]));
    }

    private function now(): int
    {
        return Clock::now($this->clock);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json(array $body): ResponseInterface
    {
        return $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
    }
}
