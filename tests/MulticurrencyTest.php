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
use Quebracho\X402\Budget;
use Quebracho\X402\EvmExact;
use Quebracho\X402\FileLedger;
use Quebracho\X402\Networks;
use Quebracho\X402\PaymentHeaders;
use Quebracho\X402\Settlement;
use Quebracho\X402\Signer;
use Quebracho\X402\TokenBlacklist;
use Quebracho\X402\X402Middleware;

/**
 * More than one stablecoin on a network: EURC beside USDC on Arc mainnet (decided 2026-11-26).
 *
 * First version: the price and the payment are in the same currency, no exchange rate. A seller offers one
 * `accepts` entry per currency it takes; the buyer's payment is matched to its own asset.
 *
 * EURC on Arc mainnet, read from the chain on 2026-11-27 (rpc.mainnet.arc.io, chain id 0x13b2): asset
 * 0xbEf5f6d51CB62b58e6A8f77868681825C6fe21c1 (Circle's list), name() "EURC", version() "2", decimals() 6,
 * authorizationState() answers (EIP-3009), isBlacklisted() answers and a made-up selector reverts.
 * Arc testnet's EURC could not be read (the RPC did not answer): it is not offered.
 */
final class MulticurrencyTest extends TestCase
{
    use TempClaims;

    private const string ARC = 'eip155:5042';
    private const string EURC = '0xbEf5f6d51CB62b58e6A8f77868681825C6fe21c1';
    private const string USDC = '0x3600000000000000000000000000000000000000';
    private const string PAY_TO = '0x000000000000000000000000000000000000dEaD';
    private const string BUYER = '0x4c0883a69102937d6231471b5dbb6204fe5129617082792ae468d01a3f362318';

    /** @var list<array> the requirements each settle was asked for */
    private array $settled = [];

    public function testTheCurrenciesAreDeclaredAsASet(): void
    {
        self::assertSame('USD', Networks::USD);
        self::assertSame('EUR', Networks::EUR);
        self::assertSame([Networks::USD, Networks::EUR], Networks::CURRENCIES);
    }

    public function testArcMainnetTakesDollarsAndEuros(): void
    {
        self::assertSame([Networks::USD, Networks::EUR], Networks::currencies(self::ARC));
    }

    public function testOtherNetworksTakeOnlyDollars(): void
    {
        foreach (['eip155:8453', 'eip155:84532', 'eip155:5042002'] as $network) {
            self::assertSame([Networks::USD], Networks::currencies($network), $network);
        }
    }

    public function testAnUnknownNetworkHasNoCurrencies(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Networks::currencies('eip155:999999');
    }

    public function testTheEuroTokenOfArc(): void
    {
        $token = Networks::token(self::ARC, Networks::EUR);
        self::assertSame(self::EURC, $token['asset']);
        self::assertSame(6, $token['decimals']);
        self::assertSame(['name' => 'EURC', 'version' => '2'], $token['extra']);
    }

    public function testTheDollarTokenIsWhatGetAlwaysSaid(): void
    {
        $token = Networks::token(self::ARC, Networks::USD);
        self::assertSame(Networks::get(self::ARC)['asset'], $token['asset']);
        self::assertSame(self::USDC, $token['asset']);
    }

    public function testAnOfferInEuros(): void
    {
        $req = Networks::requirements(self::ARC, '1.50', self::PAY_TO, currency: Networks::EUR);
        self::assertSame(self::EURC, $req['asset']);
        self::assertSame('1500000', $req['amount']);
        self::assertSame('EURC', $req['extra']['name']);
        self::assertSame('2', $req['extra']['version']);
    }

    public function testAnOfferWithoutACurrencyIsStillInDollars(): void
    {
        self::assertSame(Networks::requirements(self::ARC, '1.50', self::PAY_TO), Networks::requirements(self::ARC, '1.50', self::PAY_TO, currency: Networks::USD));
        self::assertSame(self::USDC, Networks::requirements(self::ARC, '1.50', self::PAY_TO)['asset']);
    }

    public function testACurrencyTheNetworkDoesNotTakeFailsWhenTheOfferIsBuilt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Networks::requirements('eip155:8453', '1.00', self::PAY_TO, currency: Networks::EUR);
    }

    public function testAnUnknownCurrencyFailsWhenTheOfferIsBuilt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Networks::requirements(self::ARC, '1.00', self::PAY_TO, currency: 'eur');
    }

    public function testTheEuroTokenIsAskedAboutFrozenAddresses(): void
    {
        self::assertSame('isBlacklisted', TokenBlacklist::TOKENS[self::ARC.'|'.strtolower(self::EURC)]);
    }

    // --- A seller that takes both -------------------------------------------------------------------------

    private function seller(): X402Middleware
    {
        $f = new Psr17Factory();
        $offers = [
            Networks::requirements(self::ARC, '1.00', self::PAY_TO),
            Networks::requirements(self::ARC, '0.92', self::PAY_TO, currency: Networks::EUR),
        ];
        $settle = function (array $payment, array $req): array {
            $this->settled[] = $req;

            return Settlement::mock()($payment, $req);
        };

        return new X402Middleware([new EvmExact()], static fn (ServerRequestInterface $r): array => $offers, static fn (string $k): bool => throw new \LogicException('ledger claims'), $f, $f, $settle, ledger: new FileLedger($this->claimsDir()));
    }

    private static function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], 'paid content');
            }
        };
    }

    private function required(X402Middleware $seller): array
    {
        return PaymentHeaders::decode($seller->process(new ServerRequest('GET', 'https://example.test/paid'), self::handler())->getHeaderLine(PaymentHeaders::REQUIRED));
    }

    public function testTheSellerOffersOneEntryPerCurrency(): void
    {
        $required = $this->required($this->seller());
        self::assertSame([self::USDC, self::EURC], array_column($required['accepts'], 'asset'));
    }

    public function testAPaymentInEurosSettlesOnTheEuroToken(): void
    {
        $seller = $this->seller();
        $required = $this->required($seller);
        $payment = (new EvmExact(new Signer(self::BUYER)))->pay($required, $required['accepts'][1]);
        $response = $seller->process(new ServerRequest('GET', 'https://example.test/paid', [PaymentHeaders::SIGNATURE => PaymentHeaders::encode($payment)]), self::handler());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::EURC, $this->settled[0]['asset']);
        self::assertSame('920000', $this->settled[0]['amount']);
    }

    public function testAPaymentInDollarsStillSettlesOnTheDollarToken(): void
    {
        $seller = $this->seller();
        $required = $this->required($seller);
        $payment = (new EvmExact(new Signer(self::BUYER)))->pay($required, $required['accepts'][0]);
        $seller->process(new ServerRequest('GET', 'https://example.test/paid', [PaymentHeaders::SIGNATURE => PaymentHeaders::encode($payment)]), self::handler());
        self::assertSame(self::USDC, $this->settled[0]['asset']);
        self::assertSame('1000000', $this->settled[0]['amount']);
    }

    public function testADollarSignatureRelabeledAsEurosIsRefused(): void
    {
        // Signed for the USDC offer, then relabeled as the EURC one: the signature binds the token (EIP-712
        // verifyingContract), so it does not verify under EURC's domain.
        $seller = $this->seller();
        $required = $this->required($seller);
        $payment = (new EvmExact(new Signer(self::BUYER)))->pay($required, $required['accepts'][0]);
        $payment['accepted'] = $required['accepts'][1];
        $payment['payload']['authorization']['value'] = '920000';
        $response = $seller->process(new ServerRequest('GET', 'https://example.test/paid', [PaymentHeaders::SIGNATURE => PaymentHeaders::encode($payment)]), self::handler());
        self::assertSame(402, $response->getStatusCode());
        self::assertSame([], $this->settled);
    }

    public function testAnEuroAmountBelowTheEuroPriceIsRefused(): void
    {
        $seller = $this->seller();
        $required = $this->required($seller);
        $cheap = $required['accepts'][1];
        $cheap['amount'] = '1';
        $payment = (new EvmExact(new Signer(self::BUYER)))->pay($required, $cheap);
        $response = $seller->process(new ServerRequest('GET', 'https://example.test/paid', [PaymentHeaders::SIGNATURE => PaymentHeaders::encode($payment)]), self::handler());
        self::assertSame(402, $response->getStatusCode());
        self::assertSame([], $this->settled);
    }

    // --- A buyer's dollar budget ------------------------------------------------------------------------------

    public function testADollarBudgetNeverPaysAnEuroOffer(): void
    {
        // Both tokens have 6 decimals: counting euros against a dollar cap would be silently wrong.
        $budget = Budget::usd(self::ARC, '10');
        self::assertFalse($budget->allows(Networks::requirements(self::ARC, '0.92', self::PAY_TO, currency: Networks::EUR), [new EvmExact(new Signer(self::BUYER))]));
        self::assertTrue($budget->allows(Networks::requirements(self::ARC, '1.00', self::PAY_TO), [new EvmExact(new Signer(self::BUYER))]));
    }
}
