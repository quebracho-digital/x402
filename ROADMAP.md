# quebracho/x402: roadmap

Developed in github.com/quebracho-digital/x402, which feeds
[Packagist](https://packagist.org/packages/quebracho/x402). Release = merge to `main`, tag.

## Done

- Fixed a bug of the released library: an upfront charge whose handler failed is delivered on a retry after
  its signature expired (`Sale::stored()`, `Sale::PAYMENT`). The A2A cancel claim lasts `Settlement::TTL`
  (`X402A2aMiddleware::CANCEL_CLAIM_TTL`); the server's cancel must finish within it.
- A replayed answer carries only an allowlist of headers (`Sale::REPLAY_HEADERS`, also applied by
  `Settlement::restore`) and answers with `Content-Encoding`, a `Vary` other than `Accept-Encoding`
  or a range are not stored.
- A stored state is bound to the method and resource too (`Sale::purchaseFingerprint($req, $resource)`):
  method + path + query for HTTP, `mcp://tool/<name>` for MCP.
- EURC beside USDC on Arc mainnet: `Networks::USD`/`EUR`/`CURRENCIES`, `currencies()`, `token()`, and
  `requirements(..., currency:)`; EURC is screened by `TokenBlacklist`.
- Concordium `exact` (experimental): `ConcordiumExact`, the gRPC-web node and
  `ConcordiumFacilitator`, with a finalized sponsored testnet transfer
  (2026-11-23). The audit fixed the shared ledger binding, canonical addresses
  and upfront offers; release 0.6.0.
- Budget release by the chain, deferred screening, and strict NEAR screening (D8).
- Solana devnet (`SolanaExact`, offline verify; G6).
- An index of open payments in `PaymentLedger` (`open`, `openKeys`, `close`) for a reconciler (D20).
- Events for what the library carries on without (`PaymentFault`, `AddressRejected`, `ScreeningSkipped`) and for the buyer (`PurchaseIntent`, `PurchaseOutcome`, `BudgetReclaim`); `PaymentLog` and `PaymentRecord` as listeners.
- From the demo app: `Reconciler`, `ReceiptLookup`, `AuthorizationState`, `RedisLedger`, `PayeeAllowlist`, and job mode's framework-free core (`Quebracho\X402\Job`).
- Extension points: optional `Scheme` interfaces (`SpendsOnce`, `Expires`, `AddressForm`, `VetsOffers`), a `Facilitator` given whole to the middlewares, `Seller` and `Buyer`, PSR-20 clocks, `X402Exception`.
- From the demo app: job mode's wiring (`JobDesk`, `JobDeposit`, `JobDelivery`, `JobIdOnRefusal`, `JobSlots`), `PriceList`, `SensitiveRules`, `Screening`, `Facilitators`.
- The build enforces the rules of `CONTRIBUTING.md` (`ArchitectureTest`, `DocblockTest`); the shipped OFAC list is refreshed by a daily workflow.

## Open

- [ ] Next major: remove the legacy path of `Sale::samePurchase()` that compares a state without `Sale::BOUND`
  with the offer-only fingerprint.
- [ ] Concordium out of experimental: validate on a deployment single-node
  finalization, the status-hash fallback and the offline-only verify, then
  mainnet; PLT tokens after that.
- [ ] Send the client one generic rejection code and keep the detail (which list) in the log.
- [ ] Separate allowlists for the payer and payTo roles.
- [ ] Verify the EIP-712 domains of USDC on Ethereum Sepolia, Avalanche Fuji and Polygon Amoy.
- [ ] NEAR out of experimental: RPC checks (`view_access_key`, nonce, balances).
- [ ] `Scheme` stable at 1.0.
- [ ] `Networks` as an injectable registry (today a static one), so a chain family of your own can register its networks; for 1.0.
- [ ] PHPStan level 8 (29 findings today, the library is at level 6), then typed shapes for requirement, payment and receipt.
- [ ] `HttpFacilitator::checkSettle` and `Budget::reclaim` still read EIP-3009 fields themselves; route them through the scheme once it can be tested against a live facilitator.
- [ ] Casper offers in the paying clients: `CasperExact` implements `VetsOffers` (#5).
- [ ] Nano: `NanoExact` implements `VetsOffers`, so the paying clients cap what a wallet may send; today `$send` is the only gate on the buyer side.

From [sandermuller/php-x402](https://github.com/SanderMuller/php-x402) 0.8.0,
compared on 2026-11-26:

- [ ] Buyer wallets that keep the key out of PHP: a KMS signer (AWS KMS: DER to
  r,s, low-s, recovering `v`) and HD wallets (BIP-32).
- [ ] `upto` scheme and Permit2, for amounts known after the work and tokens
  without EIP-3009. `upto` only pays off if it settles after the handler (job
  mode), not before it as there.
- [ ] Contract signatures: ERC-6492 and smart wallets (EIP-1271).
- [ ] A per-request "charge or not" predicate beside `$price`; it must fail
  closed (there, `shouldEnforce` serves free when it says no).
- [ ] Facilitators that settle asynchronously: answer `202` with an id to poll
  instead of `409 settlement_pending`; a settle result cannot be both a success
  and pending.
- [ ] One enum of error reasons, for the generic rejection code above.
- [ ] Facilitator discovery (Bazaar `/discovery/resources`) for the buyer.
- [ ] A `bin/x402 decode` CLI for the three headers.
- [ ] `MockFacilitator` able to refuse, leave pending and fail, as their
  `FakeFacilitator` does; a builder for `PAYMENT-REQUIRED` in tests.
- [ ] Optional `ext-secp256k1` fast path for signature recovery.
- [ ] Check that `PriceList` fails closed on a PCRE error, and that a listener
  throwing on an error path never hides the original exception.

## Notes

**Screening latency.** A PHP Fiber cannot make an HTTP call progress on its own: it only pauses and resumes code, with no event loop underneath. Symfony HttpClient can do the same job without one:
- `request()` returns at once, and the network moves forward whenever the code waits on a response.
- The overlap only hides latency when the tool takes as long as the API. With a fast tool, the API sets the pace on a payer's first payment; after that, the cache answers.

**NEAR.** Offline we cannot prove that the key belongs to `sender_id`, so anyone can claim a clean one. Screening on NEAR therefore needs the RPC check.
