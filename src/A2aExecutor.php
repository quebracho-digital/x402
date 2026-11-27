<?php

declare(strict_types=1);

namespace Quebracho\X402;

/**
 * What an A2A server does with a message: the seller's own code.
 *
 * Answers with a task state and parts (the agent's message), and optionally artifacts, all in the canonical
 * shape (A2a): parts are {text}, {data} (an object), {url, mediaType?, filename?} or {raw, mediaType?, filename?};
 * an artifact is {artifactId, name?, description?, parts}. An answer that is not of that shape, or an exception,
 * fails the task with a generic text: nothing the executor throws reaches the buyer.
 *
 * A priced skill (X402A2aMiddleware) is charged only when the answer's state is A2a::COMPLETED. Give a priced
 * skill a single call that ends in A2a::COMPLETED or A2a::FAILED.
 */
interface A2aExecutor
{
    /**
     * @param array<string, mixed> $message   the buyer's message, canonical
     * @param string               $taskId    the task this runs for (the server's own id)
     * @param string               $contextId the task's context
     *
     * @return array<string, mixed> `state`, `parts` and, optionally, `artifacts`, checked by the server
     */
    public function execute(array $message, string $taskId, string $contextId): array;
}
