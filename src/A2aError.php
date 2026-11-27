<?php

declare(strict_types=1);

namespace Quebracho\X402;

/**
 * Something wrong with an A2A call, as a JSON-RPC error: its code is the JSON-RPC (or A2A) code, its message
 * is fixed text that never repeats what the buyer wrote.
 */
final class A2aError extends \RuntimeException implements X402Exception
{
    /**
     * @param int|string|null       $id   the call's JSON-RPC id when it could be read, else NULL
     * @param ?array<string, mixed> $data the error's `data`, if any
     */
    public function __construct(
        string $message,
        int $code,
        public readonly int|string|null $id = null,
        public readonly ?array $data = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
