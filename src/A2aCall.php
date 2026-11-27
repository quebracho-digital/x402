<?php

declare(strict_types=1);

namespace Quebracho\X402;

/**
 * One A2A JSON-RPC call, read and checked (A2a::parse): the method in its canonical spelling, and the message in
 * the library's canonical shape (see A2a).
 */
final readonly class A2aCall
{
    /**
     * @param string                $method  A2a::SEND_MESSAGE, A2a::GET_TASK or A2a::CANCEL_TASK
     * @param array<string, mixed>  $params  `message` for a SendMessage (canonical), `id` for the others
     * @param string                $version A2a::V03 or A2a::V10, what the caller speaks
     * @param ?array<string, mixed> $message the canonical message of a SendMessage, else NULL
     */
    public function __construct(
        public string $method,
        public int|string $id,
        public array $params,
        public string $version,
        public ?array $message,
    ) {
    }
}
