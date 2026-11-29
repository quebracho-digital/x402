# A2A (agent to agent)

A seller can offer its skills to other agents over [A2A](https://a2a-protocol.org) and charge for them with x402,
and a buyer can pay such a task in band. The library speaks A2A 0.3 and 1.0 (JSON-RPC over HTTP, the `JSONRPC`
binding) and the x402 extension for A2A (spec v0.2 and v0.1 extension URIs, `A2a::EXTENSIONS`), x402 v2 only.

Not offered: streaming, push notifications, task history, authenticated cards.

## Sell

Three pieces, all PSR-15:

```php
use Quebracho\X402\{A2aServer, AgentCard, CacheTaskStore, EvmExact, Networks, X402A2aMiddleware};

// $executor implements A2aExecutor; $psr17 is a PSR-17 factory (responses and streams); $pool is a PSR-6 pool;
// $ledger is a PaymentLedger; $facilitator a Facilitator; $payTo the seller's address.

$card = new AgentCard(
    name: 'Shop agent',
    description: 'Sells reports.',
    url: 'https://agent.example.com/a2a',   // https only
    version: '1.0.0',
    skills: [['id' => 'report', 'name' => 'Report', 'description' => 'A market report.', 'tags' => ['report']]],
);
$tasks  = new CacheTaskStore($pool);        // any PSR-6 pool
$server = new A2aServer($executor, $tasks, $card, $psr17, $psr17);

$paid = new X402A2aMiddleware(
    schemes: [new EvmExact()],
    price: fn (array $message) => [Networks::requirements('eip155:5042', '0.50', $payTo, currency: Networks::EUR)],
    tasks: $tasks,        // the same store the server reads
    ledger: $ledger,      // required: a retry must be told from a second payment
    responses: $psr17,
    streams: $psr17,
    settle: $facilitator,
);
// $paid->process($request, $server): the agent card and the free calls pass through unchanged.
```

- **`AgentCard`** is served at `/.well-known/agent-card.json` and `/.well-known/agent.json`. Everything is checked when
  it is built (https URLs, the fields a skill may have), so a typo fails at deploy. By default it declares the x402
  extension as available, not required: a seller usually has free skills next to the priced ones (`x402: false`
  turns that off).
- **`A2aExecutor`** is your code: `execute(array $message, string $taskId, string $contextId): array` returns
  `state`, `parts` and optionally `artifacts`. Anything else, or an exception, fails the task with a fixed text;
  nothing the executor throws and nothing the buyer wrote is repeated in an answer.
- **`price`** gets the canonical message and returns the offers, or `null` when the skill is free.
- **`A2aTaskStore`** keeps one record per task. `CacheTaskStore` runs over any PSR-6 pool; it reads its own
  deadline against the clock, so it does not rely on the pool to expire anything.

### The flow

1. A priced message gets a task in `input-required` with `x402.payment.required`. Nothing runs. The task keeps what
   was offered and the buyer's original message for `X402A2aMiddleware::TTL` (900 s).
2. The buyer answers on that task with `x402.payment.payload`. The payment is checked against what was offered for
   that task, never against the buyer's copy or today's price, and the buyer's **original** message is what runs.
3. A completed task carries the receipt in `x402.payment.receipts`. A failed payment gets the same task back with
   `x402.payment.error` (`INVALID_SIGNATURE`, `EXPIRED_PAYMENT`, `DUPLICATE_NONCE`, `INVALID_AMOUNT`, …).

A payment buys one task: the same payment on the same task again gets the stored answer; on another task it is a
duplicate nonce. By default the payment settles after the executor answers, and only a task that ends `A2a::COMPLETED`
(state `completed`) is charged, so give a priced skill a single call that ends in `A2a::COMPLETED` or `A2a::FAILED`. With
`extra.paymentFlow = upfront` the payment settles **before** the executor runs and is charged even if the task then
fails; read [Seller](seller.md) before using it.

A paid run holds its task claim for at least `RUN_CLAIM_TTL` seconds (600): a skill must finish within it, or a second
payment could take the task. A cancel holds the claim at most `CANCEL_CLAIM_TTL` seconds (600) and must finish within it.

### Hooks

By name, as in the HTTP and MCP middlewares: `verify`, `resource`, `lookup`, `events`, `ofac`, `stop`. Specific to A2A:

- `validate: fn(array $message): ?string` says why a message cannot be sold. It runs before anything is offered or
  stored; a reason is a JSON-RPC `-32602` error.
- `payer: fn(array $message, string $payer): ?string` says why this payer cannot buy this message, once the
  signature proved who pays and before the claim.
- `duration: fn(array $message): int` is the worst case, in seconds, from the claim until the settle is sent; a
  signature that expires sooner is refused before the claim.
- `keep:` seconds a paid or rejected task stays available to `GetTask` (default `A2aServer::TTL`, one day).

## Buy

`PayingA2aClient` is a PSR-18 client you put under any A2A JSON-RPC client:

```php
use Quebracho\X402\{Budget, EvmExact, PayingA2aClient};

// $http is a PSR-18 client that does not follow redirects; $signer is the buyer's Signer; $budget a Budget.

$client = new PayingA2aClient($http, [new EvmExact($signer)], $budget, $psr17);
```

It activates the extension on every request. A `SendMessage` that comes back as a task in `input-required` with
`x402.payment.status = payment-required` and an x402 v2 `PaymentRequired` is signed and answered **once**, on the same
task and context; that answer is what the caller gets. One request, at most one payment. The budget is spent when it
signs, not only when the receipt says success.

The same screening as the other buyers applies (`events`, `ofac`, `stop`, `onRefused`, `onPaid`; see
[Buyer](buyer.md)). The wrapped client must not follow redirects: one to another host would hand it the signed
payment, which it could settle without delivering.

## See also

[Seller](seller.md) for the ledger, claims and settling; [Protections](protections.md) for what is checked.
