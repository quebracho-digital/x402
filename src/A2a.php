<?php

declare(strict_types=1);

namespace Quebracho\X402;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

/**
 * The A2A wire, read and written: two protocol versions (0.3, what the x402 extension speaks, and 1.0) and one
 * canonical shape inside the library.
 *
 * Canonical: no `kind`; roles 'user' and 'agent'; task states in A2A 0.3's lowercase spelling; parts are
 * {text}, {data} (an object), {url, mediaType?, filename?} or {raw (base64), mediaType?, filename?}. A message is
 * {role, messageId, taskId?, contextId?, parts, metadata?}; a task is {id, contextId, status: {state, message?,
 * timestamp?}, artifacts?}.
 *
 * Everything a buyer wrote is read field by field, by type, in one spelling per protocol version; a field this
 * class does not know is dropped.
 */
final class A2a
{
    public const string V03 = '0.3';
    public const string V10 = '1.0';
    /** The protocol versions this library speaks. */
    public const array VERSIONS = [self::V03, self::V10];
    public const string VERSION_HEADER = 'A2A-Version';

    /** The x402 extension, spec v0.2 (what the other SDKs write) and v0.1 (the Python client's). */
    public const string EXTENSION_V02 = 'https://github.com/google-agentic-commerce/a2a-x402/blob/main/spec/v0.2';
    public const string EXTENSION_V01 = 'https://github.com/google-a2a/a2a-x402/v0.1';
    public const array EXTENSIONS = [self::EXTENSION_V02, self::EXTENSION_V01];
    /** The headers a client activates extensions with: A2A 1.0's, and 0.3's. */
    public const array EXTENSION_HEADERS = ['A2A-Extensions', 'X-A2A-Extensions'];

    /** The metadata keys of the x402 extension (spec v0.2). */
    public const string STATUS = 'x402.payment.status';
    public const string REQUIRED = 'x402.payment.required';
    public const string PAYLOAD = 'x402.payment.payload';
    public const string RECEIPTS = 'x402.payment.receipts';
    public const string ERROR = 'x402.payment.error';

    public const string PAYMENT_REQUIRED = 'payment-required';
    public const string PAYMENT_SUBMITTED = 'payment-submitted';
    public const string PAYMENT_REJECTED = 'payment-rejected';
    public const string PAYMENT_VERIFIED = 'payment-verified';
    public const string PAYMENT_COMPLETED = 'payment-completed';
    public const string PAYMENT_FAILED = 'payment-failed';
    public const array PAYMENT_STATUSES = [
        self::PAYMENT_REQUIRED,
        self::PAYMENT_SUBMITTED,
        self::PAYMENT_REJECTED,
        self::PAYMENT_VERIFIED,
        self::PAYMENT_COMPLETED,
        self::PAYMENT_FAILED,
    ];

    /** Task states, in A2A 0.3's spelling (the canonical one). */
    public const string SUBMITTED = 'submitted';
    public const string WORKING = 'working';
    public const string INPUT_REQUIRED = 'input-required';
    public const string COMPLETED = 'completed';
    public const string FAILED = 'failed';
    public const string CANCELED = 'canceled';
    public const string REJECTED = 'rejected';
    public const string AUTH_REQUIRED = 'auth-required';
    public const array STATES = [
        self::SUBMITTED,
        self::WORKING,
        self::INPUT_REQUIRED,
        self::COMPLETED,
        self::FAILED,
        self::CANCELED,
        self::REJECTED,
        self::AUTH_REQUIRED,
    ];
    /** States a task never leaves. */
    public const array TERMINAL = [self::COMPLETED, self::FAILED, self::CANCELED, self::REJECTED];
    /** The same states in A2A 1.0's spelling. */
    public const array STATES_V10 = [
        self::SUBMITTED => 'TASK_STATE_SUBMITTED',
        self::WORKING => 'TASK_STATE_WORKING',
        self::INPUT_REQUIRED => 'TASK_STATE_INPUT_REQUIRED',
        self::COMPLETED => 'TASK_STATE_COMPLETED',
        self::FAILED => 'TASK_STATE_FAILED',
        self::CANCELED => 'TASK_STATE_CANCELED',
        self::REJECTED => 'TASK_STATE_REJECTED',
        self::AUTH_REQUIRED => 'TASK_STATE_AUTH_REQUIRED',
    ];

    public const string USER = 'user';
    public const string AGENT = 'agent';
    /** The roles in A2A 1.0's spelling. */
    public const array ROLES_V10 = [self::USER => 'ROLE_USER', self::AGENT => 'ROLE_AGENT'];

    /** JSON-RPC's error codes, and A2A's. */
    public const int PARSE_ERROR = -32700;
    public const int INVALID_REQUEST = -32600;
    public const int METHOD_NOT_FOUND = -32601;
    public const int INVALID_PARAMS = -32602;
    public const int INTERNAL_ERROR = -32603;
    public const int TASK_NOT_FOUND = -32001;
    public const int TASK_NOT_CANCELABLE = -32002;
    public const int UNSUPPORTED_OPERATION = -32004;
    public const int EXTENSION_REQUIRED = -32008;
    public const int VERSION_NOT_SUPPORTED = -32009;

    /** The largest request body read, in bytes. */
    public const int MAX_BODY = 65536;
    /** The deepest JSON nesting read. */
    public const int MAX_DEPTH = 32;
    /** The longest id (message, task, context, skill, artifact, JSON-RPC), in characters. */
    public const int MAX_ID = 128;
    /** The most parts in a message, and the most artifacts in a task. */
    public const int MAX_PARTS = 32;
    /** The longest URL in a part, in bytes. */
    public const int MAX_URL = 2048;

    /** The methods, in their canonical spelling (A2A 1.0's). */
    public const string SEND_MESSAGE = 'SendMessage';
    public const string GET_TASK = 'GetTask';
    public const string CANCEL_TASK = 'CancelTask';
    /** Every spelling of a method on the wire, and the canonical one it means. */
    public const array METHODS = [
        'message/send' => self::SEND_MESSAGE,
        'SendMessage' => self::SEND_MESSAGE,
        'tasks/get' => self::GET_TASK,
        'GetTask' => self::GET_TASK,
        'tasks/cancel' => self::CANCEL_TASK,
        'CancelTask' => self::CANCEL_TASK,
    ];
    /** The spelling of SendMessage in each version, for a request this library writes. */
    public const array SEND_MESSAGE_WIRE = [self::V03 => 'message/send', self::V10 => 'SendMessage'];

    /**
     * The request attribute that tells A2aServer a priced task was paid: its value is that task's id. Only
     * X402A2aMiddleware sets it; without it the server will not run a task that is for sale.
     */
    public const string PAID = 'x402.a2a.paid';

    /** The text of a JSON-RPC error that does not say more than its code. */
    public const string INTERNAL_TEXT = 'Internal error';

    /**
     * The version the caller speaks: from the A2A-Version header, 0.3 when there is none.
     *
     * @throws A2aError VERSION_NOT_SUPPORTED
     */
    public static function version(ServerRequestInterface $request): string
    {
        return self::versionOf($request, null);
    }

    /**
     * Whether the caller activated the x402 extension (either URI, in either header, among others).
     */
    public static function activated(ServerRequestInterface $request): bool
    {
        foreach (self::EXTENSION_HEADERS as $header) {
            foreach ($request->getHeader($header) as $line) {
                foreach (explode(',', $line) as $uri) {
                    if (\in_array(trim($uri), self::EXTENSIONS, true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Reads and checks a JSON-RPC request. The body is left rewound for whoever reads it next.
     *
     * @throws A2aError with the JSON-RPC code the answer needs, and the call's id when it could be read
     */
    public static function parse(ServerRequestInterface $request): A2aCall
    {
        $text = self::read($request->getBody());
        try {
            $body = json_decode($text, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new A2aError('Parse error', JSON_ERROR_DEPTH === $e->getCode() ? self::INVALID_REQUEST : self::PARSE_ERROR);
        }
        if (!\is_array($body) || ([] !== $body && array_is_list($body))) {
            throw new A2aError('Invalid Request', self::INVALID_REQUEST);
        }
        $id = $body['id'] ?? null;
        $readable = \is_int($id) || (\is_string($id) && \strlen($id) <= self::MAX_ID);
        if (!$readable) {
            throw new A2aError('Invalid Request', self::INVALID_REQUEST);
        }
        // A2A has no notifications: a request without an id could never carry its answer.
        if ('2.0' !== ($body['jsonrpc'] ?? null) || !\is_string($body['method'] ?? null)) {
            throw new A2aError('Invalid Request', self::INVALID_REQUEST, $id);
        }
        $version = self::versionOf($request, $id);
        $method = self::METHODS[$body['method']] ?? throw new A2aError('Method not found', self::METHOD_NOT_FOUND, $id);
        $params = $body['params'] ?? null;
        if (!\is_array($params) || ([] !== $params && array_is_list($params))) {
            throw new A2aError('Invalid params', self::INVALID_PARAMS, $id);
        }
        try {
            if (self::SEND_MESSAGE === $method) {
                $message = self::buyerMessage($params['message'] ?? null, $version);

                return new A2aCall($method, $id, ['message' => $message], $version, $message);
            }
            if (!self::isId($params['id'] ?? null)) {
                throw new A2aError('Invalid params', self::INVALID_PARAMS);
            }

            return new A2aCall($method, $id, ['id' => $params['id']], $version, null);
        } catch (A2aError $e) {
            throw new A2aError($e->getMessage(), $e->getCode(), $id, $e->data, $e);
        }
    }

    /**
     * Whether $value is an id this library accepts for a message, task, context, skill or artifact: letters,
     * digits and "_.:-", at most MAX_ID characters. Never a path, never a newline.
     */
    public static function isId(mixed $value): bool
    {
        return \is_string($value) && \strlen($value) <= self::MAX_ID && 1 === preg_match('/^[A-Za-z0-9_.:-]+$/D', $value);
    }

    /**
     * The x402 payment status a buyer's message carries: payment-submitted (with its payload) or
     * payment-rejected, only on a task, and nothing else; NULL when the message says nothing about payment.
     * A buyer cannot say a payment was verified, completed or required, nor bring receipts: those are the
     * seller's to write.
     *
     * @param array<string, mixed> $message canonical
     *
     * @throws A2aError INVALID_PARAMS
     */
    public static function paymentStatus(array $message): ?string
    {
        $metadata = \is_array($message['metadata'] ?? null) ? $message['metadata'] : [];
        if ([] === array_intersect_key($metadata, array_flip([self::STATUS, self::PAYLOAD, self::RECEIPTS, self::REQUIRED, self::ERROR]))) {
            return null;
        }
        $status = $metadata[self::STATUS] ?? null;
        $payload = $metadata[self::PAYLOAD] ?? null;
        $planted = array_key_exists(self::RECEIPTS, $metadata) || array_key_exists(self::REQUIRED, $metadata) || array_key_exists(self::ERROR, $metadata);
        $valid = match ($status) {
            self::PAYMENT_SUBMITTED => \is_array($payload) && [] !== $payload && !array_is_list($payload),
            self::PAYMENT_REJECTED => !array_key_exists(self::PAYLOAD, $metadata),
            default => false,
        };
        if (!$valid || $planted || !isset($message['taskId'])) {
            throw new A2aError('Invalid params', self::INVALID_PARAMS);
        }

        return $status;
    }

    /**
     * The payment a buyer submitted (the x402 PaymentPayload), or NULL. Call paymentStatus() first: it is the
     * one that checks the message.
     *
     * @param array<string, mixed> $message canonical
     *
     * @return ?array<string, mixed>
     */
    public static function payment(array $message): ?array
    {
        $payload = \is_array($message['metadata'] ?? null) ? ($message['metadata'][self::PAYLOAD] ?? null) : null;

        return \is_array($payload) ? $payload : null;
    }

    /**
     * A canonical task, as the wire of $version has it.
     *
     * @param array<string, mixed> $task canonical
     *
     * @return array<string, mixed>
     *
     * @throws A2aError INTERNAL_ERROR for a task that is not well formed (it is the seller's own)
     */
    public static function task(array $task, string $version): array
    {
        $v10 = self::V10 === $version;
        $state = $task['status']['state'] ?? null;
        if (!\is_string($task['id'] ?? null) || !\is_string($task['contextId'] ?? null) || !\is_string($state) || !\in_array($state, self::STATES, true)) {
            throw new A2aError(self::INTERNAL_TEXT, self::INTERNAL_ERROR);
        }
        $status = ['state' => $v10 ? self::STATES_V10[$state] : $state];
        if (\is_array($task['status']['message'] ?? null)) {
            $status['message'] = self::message($task['status']['message'], $version);
        }
        if (\is_string($task['status']['timestamp'] ?? null)) {
            $status['timestamp'] = $task['status']['timestamp'];
        }
        $out = ($v10 ? [] : ['kind' => 'task']) + ['id' => $task['id'], 'contextId' => $task['contextId'], 'status' => $status];
        if (\is_array($task['artifacts'] ?? null)) {
            $out['artifacts'] = array_map(static function (mixed $artifact) use ($version): array {
                if (!\is_array($artifact)) {
                    throw new A2aError(self::INTERNAL_TEXT, self::INTERNAL_ERROR);
                }
                $wire = array_intersect_key($artifact, ['artifactId' => 1, 'name' => 1, 'description' => 1]);

                return $wire + ['parts' => self::writeParts($artifact['parts'] ?? null, $version)] + array_intersect_key($artifact, ['metadata' => 1]);
            }, array_values($task['artifacts']));
        }

        return $out;
    }

    /**
     * A canonical message, as the wire of $version has it.
     *
     * @param array<string, mixed> $message canonical
     *
     * @return array<string, mixed>
     *
     * @throws A2aError INTERNAL_ERROR
     */
    public static function message(array $message, string $version): array
    {
        $v10 = self::V10 === $version;
        $role = $message['role'] ?? null;
        if (!\is_string($role) || !isset(self::ROLES_V10[$role])) {
            throw new A2aError(self::INTERNAL_TEXT, self::INTERNAL_ERROR);
        }
        $out = ($v10 ? [] : ['kind' => 'message']) + ['role' => $v10 ? self::ROLES_V10[$role] : $role] + array_intersect_key($message, ['messageId' => 1, 'taskId' => 1, 'contextId' => 1]);
        $out['parts'] = self::writeParts($message['parts'] ?? null, $version);

        return $out + array_intersect_key($message, ['metadata' => 1]);
    }

    /**
     * A task as a handler wrote it, in either version, as the canonical task.
     *
     * @param array<string, mixed> $wire
     *
     * @return array<string, mixed>
     *
     * @throws A2aError INTERNAL_ERROR for anything that is not a task of A2A 0.3 or 1.0
     */
    public static function readTask(array $wire): array
    {
        try {
            $state = self::readState($wire['status']['state'] ?? null);
            if (!\is_string($wire['id'] ?? null) || !\is_string($wire['contextId'] ?? null) || (isset($wire['kind']) && 'task' !== $wire['kind'])) {
                throw new A2aError(self::INTERNAL_TEXT, self::INTERNAL_ERROR);
            }
            $status = ['state' => $state];
            if (\is_array($wire['status']['message'] ?? null)) {
                $status['message'] = self::readMessage($wire['status']['message']);
            }
            if (\is_string($wire['status']['timestamp'] ?? null)) {
                $status['timestamp'] = $wire['status']['timestamp'];
            }
            $task = ['id' => $wire['id'], 'contextId' => $wire['contextId'], 'status' => $status];
            if (\is_array($wire['artifacts'] ?? null)) {
                $task['artifacts'] = array_map(static fn (mixed $artifact): array => self::readArtifact($artifact), array_values($wire['artifacts']));
            }

            return $task;
        } catch (A2aError $e) {
            throw new A2aError(self::INTERNAL_TEXT, self::INTERNAL_ERROR, null, null, $e);
        }
    }

    /**
     * Parts in the canonical shape, checked: what an executor answers with. A part that is not one of the four
     * kinds, or a list that is empty or too long, is refused.
     *
     * @return list<array<string, mixed>>
     *
     * @throws A2aError INVALID_PARAMS
     */
    public static function canonicalParts(mixed $parts): array
    {
        return self::readParts($parts, self::V10);
    }

    /**
     * Artifacts in the canonical shape, checked: [] when there are none.
     *
     * @return list<array<string, mixed>>
     *
     * @throws A2aError INVALID_PARAMS
     */
    public static function canonicalArtifacts(mixed $artifacts): array
    {
        if (null === $artifacts || [] === $artifacts) {
            return [];
        }
        if (!\is_array($artifacts) || !array_is_list($artifacts) || \count($artifacts) > self::MAX_PARTS) {
            throw new A2aError('Invalid params', self::INVALID_PARAMS);
        }

        return array_map(static fn (mixed $artifact): array => self::readArtifact($artifact, self::V10, self::INVALID_PARAMS), $artifacts);
    }

    /**
     * A message of the agent's own: a new id, no metadata.
     *
     * @param list<array<string, mixed>> $parts    canonical
     * @param array<string, mixed>       $metadata
     *
     * @return array<string, mixed>
     */
    public static function agentMessage(string $taskId, string $contextId, array $parts, array $metadata = []): array
    {
        $message = ['role' => self::AGENT, 'messageId' => self::newId(), 'taskId' => $taskId, 'contextId' => $contextId, 'parts' => $parts];

        return [] === $metadata ? $message : $message + ['metadata' => $metadata];
    }

    /**
     * A JSON-RPC success answer.
     *
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    public static function result(int|string|null $id, array $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * A JSON-RPC error answer.
     *
     * @param ?array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function error(int|string|null $id, int $code, string $message, ?array $data = null): array
    {
        $error = ['code' => $code, 'message' => $message];

        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => null === $data ? $error : $error + ['data' => $data]];
    }

    /**
     * ISO 8601, UTC, as A2A writes a task's timestamp.
     */
    public static function timestamp(int $unix): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $unix);
    }

    /**
     * A new id: a UUID v4, 122 random bits, so nobody can guess a task.
     */
    public static function newId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function versionOf(ServerRequestInterface $request, int|string|null $id): string
    {
        return match (trim($request->getHeaderLine(self::VERSION_HEADER))) {
            '', self::V03 => self::V03,
            self::V10 => self::V10,
            default => throw new A2aError('Version not supported', self::VERSION_NOT_SUPPORTED, $id, ['supported' => self::VERSIONS]),
        };
    }

    private static function read(StreamInterface $body): string
    {
        $seekable = $body->isSeekable();
        try {
            if ($seekable) {
                $body->rewind();
            }
            if (null !== $body->getSize() && $body->getSize() > self::MAX_BODY) {
                throw new A2aError('Invalid Request', self::INVALID_REQUEST);
            }
            $text = '';
            while (!$body->eof() && \strlen($text) <= self::MAX_BODY) {
                $chunk = $body->read(8192);
                if ('' === $chunk) {
                    break;
                }
                $text .= $chunk;
            }
            if (\strlen($text) > self::MAX_BODY) {
                throw new A2aError('Invalid Request', self::INVALID_REQUEST);
            }

            return $text;
        } finally {
            if ($seekable) {
                $body->rewind();
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function buyerMessage(mixed $raw, string $version): array
    {
        if (!\is_array($raw) || array_is_list($raw) || ($raw['role'] ?? null) !== (self::V03 === $version ? self::USER : self::ROLES_V10[self::USER])) {
            throw new A2aError('Invalid params', self::INVALID_PARAMS);
        }
        if (!self::isId($raw['messageId'] ?? null)) {
            throw new A2aError('Invalid params', self::INVALID_PARAMS);
        }
        $message = ['role' => self::USER, 'messageId' => $raw['messageId']];
        foreach (['taskId', 'contextId'] as $field) {
            if (null !== ($raw[$field] ?? null)) {
                if (!self::isId($raw[$field])) {
                    throw new A2aError('Invalid params', self::INVALID_PARAMS);
                }
                $message[$field] = $raw[$field];
            }
        }
        $message['parts'] = self::readParts($raw['parts'] ?? null, $version);
        $metadata = $raw['metadata'] ?? null;
        if (null !== $metadata && (!\is_array($metadata) || ([] !== $metadata && array_is_list($metadata)))) {
            throw new A2aError('Invalid params', self::INVALID_PARAMS);
        }
        if ([] !== $metadata && null !== $metadata) {
            $message['metadata'] = $metadata;
        }

        return $message;
    }

    /**
     * @param ?string $version the part's spelling; NULL: by the part itself (a `kind` is A2A 0.3's)
     *
     * @return list<array<string, mixed>>
     */
    private static function readParts(mixed $parts, ?string $version, int $code = self::INVALID_PARAMS): array
    {
        if (!\is_array($parts) || [] === $parts || !array_is_list($parts) || \count($parts) > self::MAX_PARTS) {
            throw new A2aError('Invalid params', $code);
        }

        return array_map(static fn (mixed $part): array => self::readPart($part, $version, $code), $parts);
    }

    /**
     * @return array<string, mixed>
     */
    private static function readPart(mixed $part, ?string $version, int $code): array
    {
        $invalid = static fn (): A2aError => new A2aError('Invalid params', $code);
        if (!\is_array($part) || array_is_list($part)) {
            throw $invalid();
        }
        $version ??= \array_key_exists('kind', $part) ? self::V03 : self::V10;
        if (self::V03 === $version) {
            return match ($part['kind'] ?? null) {
                'text' => \is_string($part['text'] ?? null) ? ['text' => $part['text']] : throw $invalid(),
                'data' => self::isObject($part['data'] ?? null) ? ['data' => $part['data']] : throw $invalid(),
                'file' => self::readFile($part['file'] ?? null, $invalid),
                default => throw $invalid(),
            };
        }
        $present = array_values(array_filter(['text', 'raw', 'url', 'data'], static fn (string $member): bool => null !== ($part[$member] ?? null)));
        if (1 !== \count($present)) {
            throw $invalid();
        }
        $out = match ($present[0]) {
            'text' => \is_string($part['text']) ? ['text' => $part['text']] : throw $invalid(),
            'data' => self::isObject($part['data']) ? ['data' => $part['data']] : throw $invalid(),
            'url' => self::isUrl($part['url']) ? ['url' => $part['url']] : throw $invalid(),
            default => self::isBase64($part['raw']) ? ['raw' => $part['raw']] : throw $invalid(),
        };

        return self::describe($out, $part, 'mediaType', 'filename', $invalid);
    }

    /**
     * @return array<string, mixed>
     */
    private static function readFile(mixed $file, \Closure $invalid): array
    {
        if (!\is_array($file) || array_is_list($file) || (null === ($file['uri'] ?? null)) === (null === ($file['bytes'] ?? null))) {
            throw $invalid();
        }
        $out = null !== ($file['uri'] ?? null)
            ? (self::isUrl($file['uri']) ? ['url' => $file['uri']] : throw $invalid())
            : (self::isBase64($file['bytes']) ? ['raw' => $file['bytes']] : throw $invalid());

        return self::describe($out, $file, 'mimeType', 'name', $invalid);
    }

    /**
     * Adds the media type and the file name, when the source has them (each a string).
     *
     * @param array<string, mixed> $out
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>
     */
    private static function describe(array $out, array $source, string $type, string $name, \Closure $invalid): array
    {
        foreach (['mediaType' => $type, 'filename' => $name] as $canonical => $field) {
            if (null !== ($source[$field] ?? null)) {
                $out[$canonical] = \is_string($source[$field]) ? $source[$field] : throw $invalid();
            }
        }

        return $out;
    }

    private static function isObject(mixed $value): bool
    {
        return \is_array($value) && ([] === $value || !array_is_list($value));
    }

    private static function isUrl(mixed $value): bool
    {
        if (!\is_string($value) || \strlen($value) > self::MAX_URL) {
            return false;
        }
        $parts = parse_url($value);

        return false !== $parts && \in_array($parts['scheme'] ?? null, ['http', 'https'], true) && '' !== ($parts['host'] ?? '');
    }

    private static function isBase64(mixed $value): bool
    {
        return \is_string($value) && '' !== $value && false !== base64_decode($value, true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function writeParts(mixed $parts, string $version): array
    {
        if (!\is_array($parts) || !array_is_list($parts)) {
            throw new A2aError(self::INTERNAL_TEXT, self::INTERNAL_ERROR);
        }

        return array_map(static function (mixed $part) use ($version): array {
            $canonical = self::readPart($part, self::V10, self::INTERNAL_ERROR);
            if (self::V10 === $version) {
                return $canonical;
            }
            if (isset($canonical['text'])) {
                return ['kind' => 'text', 'text' => $canonical['text']];
            }
            if (isset($canonical['data'])) {
                return ['kind' => 'data', 'data' => $canonical['data']];
            }
            $file = [isset($canonical['url']) ? 'uri' : 'bytes' => $canonical['url'] ?? $canonical['raw']];
            foreach (['mediaType' => 'mimeType', 'filename' => 'name'] as $from => $to) {
                if (isset($canonical[$from])) {
                    $file[$to] = $canonical[$from];
                }
            }

            return ['kind' => 'file', 'file' => $file];
        }, $parts);
    }

    private static function readState(mixed $state): string
    {
        if (\is_string($state) && \in_array($state, self::STATES, true)) {
            return $state;
        }
        $canonical = \is_string($state) ? array_search($state, self::STATES_V10, true) : false;

        return \is_string($canonical) ? $canonical : throw new A2aError(self::INTERNAL_TEXT, self::INTERNAL_ERROR);
    }

    /**
     * @param array<string, mixed> $wire
     *
     * @return array<string, mixed>
     */
    private static function readMessage(array $wire): array
    {
        $role = $wire['role'] ?? null;
        $role = \is_string($role) ? (array_search($role, self::ROLES_V10, true) ?: $role) : null;
        if (!\in_array($role, [self::USER, self::AGENT], true)) {
            throw new A2aError(self::INTERNAL_TEXT, self::INTERNAL_ERROR);
        }
        $message = ['role' => $role, 'messageId' => \is_string($wire['messageId'] ?? null) ? $wire['messageId'] : self::newId()];
        foreach (['taskId', 'contextId'] as $field) {
            if (\is_string($wire[$field] ?? null)) {
                $message[$field] = $wire[$field];
            }
        }
        $message['parts'] = [] === ($wire['parts'] ?? null) ? [] : self::readParts($wire['parts'] ?? null, null, self::INTERNAL_ERROR);
        if (\is_array($wire['metadata'] ?? null) && [] !== $wire['metadata']) {
            $message['metadata'] = $wire['metadata'];
        }

        return $message;
    }

    /**
     * @return array<string, mixed>
     */
    private static function readArtifact(mixed $artifact, ?string $version = null, int $code = self::INTERNAL_ERROR): array
    {
        if (!\is_array($artifact) || !self::isId($artifact['artifactId'] ?? null)) {
            throw new A2aError('Invalid params', $code);
        }
        $out = ['artifactId' => $artifact['artifactId']];
        foreach (['name', 'description'] as $field) {
            if (null !== ($artifact[$field] ?? null)) {
                $out[$field] = \is_string($artifact[$field]) ? $artifact[$field] : throw new A2aError('Invalid params', $code);
            }
        }
        $out['parts'] = self::readParts($artifact['parts'] ?? null, $version, $code);
        if (\is_array($artifact['metadata'] ?? null) && [] !== $artifact['metadata']) {
            $out['metadata'] = $artifact['metadata'];
        }

        return $out;
    }
}
