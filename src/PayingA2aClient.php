<?php

declare(strict_types=1);

namespace Quebracho\X402;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * A PSR-18 client that pays A2A tasks in band (the x402 extension for A2A, spec v0.2, standalone flow).
 *
 * Put it under any A2A JSON-RPC client. It activates the extension on every request. A SendMessage that
 * comes back as a task in input-required with x402.payment.status payment-required and an
 * x402.payment.required (x402Version 2) is signed and answered once, on the same task and context, with
 * x402.payment.status payment-submitted and x402.payment.payload; that answer is what the caller gets. The
 * budget is spent when it signs, not only when the receipt says success === true. One request, at most one
 * payment: whatever the seller answers to it is returned as it is.
 *
 * The wrapped client must not follow redirects: one to another host would hand it the signed payment, which
 * it could settle without delivering.
 */
final class PayingA2aClient implements ClientInterface
{
    /**
     * @param Scheme[]                  $schemes
     *                                             The schemes this buyer can pay with, each holding its key
     * @param ?\Closure                 $onPaid
     *                                             fn(string $taskId, array $req, array $receipt): void — every receipt of
     *                                             a payment, settled or not, e.g. to show or log it.
     * @param ?EventDispatcherInterface $events
     *                                             Dispatches an AddressCheck on each offer's payTo before signing it, and reports
     *                                             PurchaseIntent, PurchaseOutcome and BudgetReclaim; NULL: only OFAC screens
     * @param ?\Closure                 $onRefused
     *                                             fn(array $req, string $reason): void — each offer not paid, and why
     *                                             (no_scheme, not_allowed, or the screening's reason), e.g. to tell the
     *                                             user the price it refused
     * @param ?OfacSdn                  $ofac
     *                                             OFAC's SDN list, asked first about every address (AddressCheck), with or without $events;
     *                                             NULL: the one shipped with the library. Pass new OfacSdn($file) with the file OfacSdn::sync() keeps fresh
     * @param ?Stop                     $stop
     *                                             While its file exists nothing is signed: the offer is refused as payments_paused and the caller sees the offer itself. NULL: no stop switch
     */
    public function __construct(
        private readonly ClientInterface $client,
        private readonly array $schemes,
        private readonly Budget $budget,
        private readonly StreamFactoryInterface $streams,
        private readonly ?\Closure $onPaid = null,
        private readonly ?EventDispatcherInterface $events = null,
        private readonly ?\Closure $onRefused = null,
        private readonly ?OfacSdn $ofac = null,
        private readonly ?Stop $stop = null,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $request = $this->activated($request);
        $body = $request->getBody();
        $call = json_decode((string) $body, true);
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $response = $this->client->sendRequest($request);
        if (!is_array($call) || !isset($call['id']) || !is_string($call['method'] ?? null) || A2a::SEND_MESSAGE !== (A2a::METHODS[$call['method']] ?? null)) {
            return $response;
        }
        $version = trim($request->getHeaderLine(A2a::VERSION_HEADER));
        $version = '' === $version ? A2a::V03 : $version;
        if (!in_array($version, A2a::VERSIONS, true)) {
            return $response;
        }
        [$response, $task, $required] = $this->offer($response, $call['id']);
        if (null === $task || null === $required) {
            return $response;
        }
        $taskId = $task['id'];
        if ($this->stop?->engaged()) {
            // Stopped by hand: nothing is reserved or signed, the caller sees the offer itself.
            $this->refuse([], Stop::REASON, $taskId);

            return $response;
        }

        // Expired signatures the seller never used no longer count.
        $this->budget->reclaim($this->events);
        // The first offer we have a scheme for and the budget allows.
        foreach ($required['accepts'] as $req) {
            [$scheme, $reason] = $this->budget->choose($this->schemes, $req, $this->events, $this->ofac);
            // Checked again and counted in one step: the screening may have yielded, and
            // payments running concurrently on this budget must not all pass the cap.
            if (null === $reason && !$this->budget->reserve($req, $this->schemes)) {
                $reason = 'not_allowed';
            }
            // Switched on while the screening ran: the reservation is given back and nothing is signed.
            if (null === $reason && $this->stop?->engaged()) {
                $this->budget->release($req);
                $reason = Stop::REASON;
            }
            if (null !== $reason) {
                $this->refuse(is_array($req) ? $req : [], $reason, $taskId);
                if (Stop::REASON === $reason) {
                    return $response;
                }
                continue;
            }
            // Reserved, then signed: a signed authorization is money the seller can settle
            // on its own, whatever it answers.
            try {
                $payment = $scheme->pay($required, $req);
                $message = A2a::message([
                    'role' => A2a::USER,
                    'messageId' => A2a::newId(),
                    'taskId' => $taskId,
                    'contextId' => $task['contextId'],
                    'parts' => [['text' => 'payment']],
                    'metadata' => [A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => $payment],
                ], $version);
                $paid = $request->withBody($this->streams->createStream(json_encode(
                    ['params' => ['message' => $message]] + $call,
                    JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                )))->withoutHeader('Content-Length');
            } catch (\Throwable $e) {
                // Never left this process: a failed signature spends nothing.
                $this->budget->release($req);
                Events::report($this->events, new PurchaseOutcome(PurchaseOutcome::RELEASED, $req, error: $e, tool: $taskId));

                throw $e;
            }
            Events::report($this->events, PurchaseIntent::of($scheme, $payment, $req));
            try {
                $response = $this->buffered($this->client->sendRequest($paid));
            } catch (\Throwable $e) {
                // It may have reached the seller: kept as unsettled, to be reclaimed once expired.
                $this->budget->unsettled($req, $payment);
                Events::report($this->events, new PurchaseOutcome(PurchaseOutcome::UNSETTLED, $req, error: $e, tool: $taskId));

                throw $e;
            }
            $receipt = $this->receipt($response, $call['id']);
            if (null !== $receipt) {
                try {
                    $this->onPaid?->__invoke($taskId, $req, $receipt);
                } catch (\Throwable) {
                    // ponytail: errors of a logging callback are dropped, as Sale::outcome drops them.
                }
            }
            if (($receipt['success'] ?? null) !== true) {
                $this->budget->unsettled($req, $payment);
                $why = is_array($receipt) && is_string($receipt['errorReason'] ?? null) ? $receipt['errorReason'] : null;
                Events::report($this->events, new PurchaseOutcome(PurchaseOutcome::UNSETTLED, $req, $why, $receipt, tool: $taskId));
            } else {
                Events::report($this->events, new PurchaseOutcome(PurchaseOutcome::PAID, $req, receipt: $receipt, tool: $taskId));
            }

            return $response;
        }

        // Nothing we can or may pay: the caller sees the offer itself.
        return $response;
    }

    /**
     * The request with the x402 extension activated in both headers, next to what the caller listed.
     */
    private function activated(RequestInterface $request): RequestInterface
    {
        foreach (A2a::EXTENSION_HEADERS as $header) {
            $listed = [];
            foreach ($request->getHeader($header) as $line) {
                foreach (explode(',', $line) as $uri) {
                    if ('' !== trim($uri)) {
                        $listed[] = trim($uri);
                    }
                }
            }
            if (!in_array(A2a::EXTENSION_V02, $listed, true)) {
                $listed[] = A2a::EXTENSION_V02;
            }
            $request = $request->withHeader($header, implode(', ', $listed));
        }

        return $request;
    }

    /**
     * Whether the answer is a payable offer: our call's answer, a task in input-required, payment-required
     * with an x402 v2 PaymentRequired, a task id this library accepts. Everything in it is the seller's.
     *
     * @return array{ResponseInterface, ?array<string, mixed>, ?array<string, mixed>}
     *                                                                                The response with a fresh body (we read it), the task and its PaymentRequired
     */
    private function offer(ResponseInterface $response, mixed $id): array
    {
        $response = $this->buffered($response);
        $out = json_decode((string) $response->getBody(), true);
        if (!is_array($out) || ($out['id'] ?? null) !== $id || !is_array($out['result'] ?? null)) {
            return [$response, null, null];
        }
        try {
            $task = A2a::readTask($out['result']);
        } catch (A2aError) {
            return [$response, null, null];
        }
        $metadata = $task['status']['message']['metadata'] ?? null;
        $required = is_array($metadata) ? ($metadata[A2a::REQUIRED] ?? null) : null;
        if (
            A2a::INPUT_REQUIRED !== $task['status']['state']
            || !A2a::isId($task['id'])
            || !A2a::isId($task['contextId'])
            || !is_array($metadata)
            || A2a::PAYMENT_REQUIRED !== ($metadata[A2a::STATUS] ?? null)
            || !is_array($required)
            || 2 !== ($required['x402Version'] ?? null)
            || !is_array($required['accepts'] ?? null)
            || [] === $required['accepts']
            || !array_is_list($required['accepts'])
        ) {
            return [$response, null, null];
        }

        return [$response, $task, $required];
    }

    /**
     * The last receipt the seller wrote on the task it answered.
     *
     * @return ?array<string, mixed>
     */
    private function receipt(ResponseInterface $response, mixed $id): ?array
    {
        $out = json_decode((string) $response->getBody(), true);
        if (!is_array($out) || ($out['id'] ?? null) !== $id || !is_array($out['result'] ?? null)) {
            return null;
        }
        try {
            $task = A2a::readTask($out['result']);
        } catch (A2aError) {
            return null;
        }
        $receipts = $task['status']['message']['metadata'][A2a::RECEIPTS] ?? null;
        $last = is_array($receipts) && [] !== $receipts ? end($receipts) : null;

        return is_array($last) ? $last : null;
    }

    /**
     * The response with a body that can be read again.
     */
    private function buffered(ResponseInterface $response): ResponseInterface
    {
        return $response->withBody($this->streams->createStream((string) $response->getBody()));
    }

    /**
     * @param array<string, mixed> $req
     */
    private function refuse(array $req, string $reason, string $taskId): void
    {
        Events::report($this->events, new PurchaseOutcome(PurchaseOutcome::REFUSED, $req, $reason, tool: $taskId));
        try {
            $this->onRefused?->__invoke($req, $reason);
        } catch (\Throwable) {
            // ponytail: a failing refusal callback is dropped; the offer still goes to the caller.
        }
    }
}
