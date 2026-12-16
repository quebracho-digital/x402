# quebracho/x402

[![Packagist version](https://img.shields.io/packagist/v/quebracho/x402)](https://packagist.org/packages/quebracho/x402)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![x402](https://img.shields.io/badge/payments-x402-2F6FEB)](https://www.x402.org/)
[![PSR-15 and PSR-18](https://img.shields.io/badge/PSR-15%20%C2%B7%2018-777BB4)](https://www.php-fig.org/psr/)
![No framework](https://img.shields.io/badge/framework-none-lightgrey)
[![PHPStan level 6](https://img.shields.io/badge/PHPStan-level%206-4F5B93)](phpstan.dist.neon)
[![CI: ci](https://img.shields.io/github/actions/workflow/status/quebracho-digital/x402/ci.yml?branch=main&label=ci)](https://github.com/quebracho-digital/x402/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

[x402](https://www.x402.org/) payments for PHP: sign and verify payments, a
PSR-15 middleware for sellers and a PSR-18 client for buyers. No framework. MIT.

**TL;DR**

- **Sell:** a PSR-15 middleware (`X402Middleware`) or an MCP one
  (`X402McpMiddleware`) answers `402`, verifies the payment offline, runs your
  handler once per payment and settles through a facilitator.
- **Buy:** `PayingHttpClient` / `PayingMcpClient` pay a `402` once, inside a
  per-network budget.
- **Safe by default:** OFAC screening is on, a replayed payment never runs your
  handler, a ledger state authorizes only the offer it paid for, and mock mode
  exists only by name.
- **Discovery:** the 402 can carry the `bazaar` extension (`Bazaar::http()`,
  `Bazaar::mcp()`), so a facilitator's catalogue lists what you sell.
- **Chains:** EVM (EIP-3009), Solana; NEAR, Casper and Concordium are experimental.

## Install

```bash
composer require quebracho/x402
```

Needs PHP 8.3+, `ext-gmp`, `ext-mbstring`, `ext-sodium`, any PSR-7/17 implementation (e.g.
`nyholm/psr7`) and, for buying, any PSR-18 client.

Upgrading: read [UPGRADE.md](UPGRADE.md) (from 0.3, OFAC screening is on by default).

## Sell

```php
use Quebracho\X402\{EvmExact, Facilitators, FileLedger, Networks, Seller};

$facilitator = Facilitators::from('https://x402.org/facilitator', $psr18, $psr17, $psr17);
$middleware = Seller::with([new EvmExact()], $facilitator, $psr17, $psr17)
    ->ledger(new FileLedger('/var/lib/x402/ledger'))
    // Price per request: a list of offers, or null when it is free.
    ->http(fn ($request) => [Networks::requirements('eip155:84532', '0.01', $payTo)]);
```

Unpaid → `402` with `PAYMENT-REQUIRED`. Paid → verify offline, verify with the
facilitator, claim, run the handler, settle only on 2xx, answer with
`PAYMENT-RESPONSE`. The ledger makes each payment buy one delivery and replays
the answer to a retry. `Facilitators::from('mock', …)` is mock mode (real
verification, nothing moves), never the default. `Seller` only names the
options: `new X402Middleware(...)` takes the same ones by position.
Give the facilitator's `$psr18` a timeout: PSR-18 has none, and a
settlement that never answers holds the request for as long as the client
waits. In the default flow the handler runs before the settlement; use
`extra.paymentFlow = 'upfront'` for a handler with an effect you cannot undo.

```mermaid
flowchart TD
    A[Request] --> B{Payment header?}
    B -- no --> C[402 + PAYMENT-REQUIRED]
    B -- yes --> D[Verify offline + screen payer]
    D -- invalid --> C
    D -- ok --> E[Claim: one signature, one delivery]
    E -- already claimed --> F[Refuse, handler not run]
    E -- ok --> G{paymentFlow}
    G -- default --> H[Run handler]
    H -- 2xx --> I[Settle]
    H -- error --> J[Free the claim, no charge]
    I -- ok --> K[Response + PAYMENT-RESPONSE]
    I -- fails --> L[Output withheld]
    G -- upfront --> M[Settle]
    M -- ok --> N[Run handler, receipt always returned]
    M -- fails --> L
```

Everything else about selling is in [docs/seller.md](docs/seller.md): the
optional hooks, the payment ledger and its reconciler, events and logs,
facilitators (generic, Circle, your own chain), discovery (`bazaar`), MCP and
job mode.

## Buy

```php
use Quebracho\X402\{Budget, Buyer, EvmExact, Signer};

$client = Buyer::with([new EvmExact(new Signer($testnetKey))], Budget::usd('eip155:84532', '0.05'))
    ->http($psr18);   // $psr18 must not follow redirects
```

It pays a `402` once and retries, and hands back the `Response` as it
came: a `200` that still carries a payment request is not the resource, so
the code reading it must check. For MCP use `->mcp($psr18, $psr17)`. Budget,
allowlist of sellers and timeouts: [docs/buyer.md](docs/buyer.md).

## Guides

| Guide | What is in it |
|---|---|
| [docs/seller.md](docs/seller.md) | hooks, payment ledger, events and logs, facilitators, discovery (`bazaar`), MCP, job mode |
| [docs/a2a.md](docs/a2a.md) | A2A 0.3 and 1.0: the agent card, a paid skill, paying a task in band |
| [docs/buyer.md](docs/buyer.md) | budget, seller allowlist, timeouts |
| [docs/networks.md](docs/networks.md) | built-in networks, adding an EVM chain |
| [docs/screening.md](docs/screening.md) | OFAC (on by default), more lists, listeners |
| [docs/protections.md](docs/protections.md) | what is checked, layer by layer, and the known limits |
| [docs/extending.md](docs/extending.md) | the interfaces, building by name (`Seller`, `Buyer`), adding a facilitator or a chain family |
| [docs/near.md](docs/near.md), [docs/casper.md](docs/casper.md), [docs/concordium.md](docs/concordium.md) | the experimental schemes |
| [UPGRADE.md](UPGRADE.md), [ROADMAP.md](ROADMAP.md) | moving between versions, what comes next |

## Networks

Built in: the demo testnets (Base Sepolia, Arc testnet, Ethereum Sepolia,
Avalanche Fuji, Polygon Amoy, Solana devnet), **Arc mainnet** (`eip155:5042`)
and **Ethereum mainnet** (there to be *read*: the blacklist check is free;
settling there costs real gas). Any EVM chain whose token has
`transferWithAuthorization` is a `Networks::add(...)` away, see
[docs/networks.md](docs/networks.md). Concordium's testnet and mainnet are
built in as `ccd:*`: native CCD, priced in CCD with
`Networks::requirementsInToken()` (not in dollars).

## Schemes

`Scheme` (`supports`, `pay`, `verify`, `payer`) is one chain family; experimental
until 1.0. What else the library needs to know about a chain (the payment's
identity, its expiry, what an address is, what a buyer may sign) the scheme says
through optional interfaces, so a new family is added without touching the
core: [docs/extending.md](docs/extending.md).

- `EvmExact`: the stable one.
- `SolanaExact` (`solana:*`, devnet USDC built in): offline verification of one
  TransferChecked; smart wallets and lookup tables are refused. The offer needs
  `extra.feePayer` (`HttpFacilitator::feePayer`).
- `NearExact` (`near:testnet`): experimental, see [docs/near.md](docs/near.md).
- `CasperExact` (`casper:casper`, `casper:casper-test`): experimental, see
  [docs/casper.md](docs/casper.md).
- `ConcordiumExact` (`ccd:*`): experimental; a V1 sponsored CCD transfer signed
  by the buyer and sponsored by `ConcordiumFacilitator`, which verifies the
  sender's signature against the account's on-chain keys and waits for
  finalization. See [docs/concordium.md](docs/concordium.md).

## Frameworks without PSR-7

Drupal and Symfony speak HttpFoundation: bridge both ways with
`symfony/psr-http-message-bridge` and a PSR-17 factory. That buffers the body,
so streamed and file responses lose their laziness; fine for paid JSON or
Markdown. The steps are plain calls underneath (`Scheme::verify`,
`Settlement::key`, `Settlement::run`, a `Facilitator`), so a framework can
charge without PSR-15 too.

## Tests

```bash
composer check   # phpunit (no network), PHPStan, php-cs-fixer, dependency analyser
```

The rules the code follows, and which of them the build enforces:
[CONTRIBUTING.md](CONTRIBUTING.md).

See [NOTICE](NOTICE) for the origin of some classes.
