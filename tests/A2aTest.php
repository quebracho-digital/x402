<?php

declare(strict_types=1);

namespace Quebracho\X402\Tests;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quebracho\X402\A2a;
use Quebracho\X402\A2aCall;
use Quebracho\X402\A2aError;
use Quebracho\X402\X402Exception;

/**
 * The A2A wire: two protocol versions (0.3, what the x402 extension speaks, and 1.0), one canonical shape inside.
 *
 * Canonical (what the rest of the library handles): no `kind`; roles 'user'/'agent'; states in A2A 0.3's
 * lowercase spelling; parts as {text}, {data}, {url, mediaType?, filename?} or {raw, mediaType?, filename?}.
 */
final class A2aTest extends TestCase
{
    private static function rpc(array|string $body, array $headers = []): ServerRequest
    {
        return new ServerRequest('POST', 'https://example.test/a2a', $headers + ['Content-Type' => 'application/json'], is_string($body) ? $body : json_encode($body));
    }

    private static function send(array $message, string $method = 'message/send', mixed $id = 1, array $headers = []): ServerRequest
    {
        return self::rpc(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => ['message' => $message]], $headers);
    }

    private static function message03(array $extra = []): array
    {
        return $extra + ['kind' => 'message', 'role' => 'user', 'messageId' => 'm-1', 'parts' => [['kind' => 'text', 'text' => 'check 0xabc']]];
    }

    private static function message10(array $extra = []): array
    {
        return $extra + ['role' => 'ROLE_USER', 'messageId' => 'm-1', 'parts' => [['text' => 'check 0xabc']]];
    }

    private static function code(\Closure $fn): int
    {
        try {
            $fn();
        } catch (A2aError $e) {
            return $e->getCode();
        }
        self::fail('No A2aError');
    }

    // --- Versions and extension activation ---------------------------------------------------------------

    public function testNoVersionHeaderMeans03(): void
    {
        self::assertSame(A2a::V03, A2a::version(self::send(self::message03())));
    }

    public function testAnEmptyVersionHeaderMeans03(): void
    {
        self::assertSame(A2a::V03, A2a::version(self::send(self::message03(), headers: ['A2A-Version' => ''])));
    }

    public function testVersion10IsReadFromTheHeader(): void
    {
        self::assertSame(A2a::V10, A2a::version(self::send(self::message10(), headers: ['A2A-Version' => '1.0'])));
    }

    #[DataProvider('unsupportedVersions')]
    public function testAnUnsupportedVersionIsRefused(string $version): void
    {
        self::assertSame(A2a::VERSION_NOT_SUPPORTED, self::code(fn () => A2a::version(self::send(self::message10(), headers: ['A2A-Version' => $version]))));
    }

    public static function unsupportedVersions(): iterable
    {
        yield 'next major' => ['2.0'];
        yield 'with patch' => ['1.0.0'];
        yield 'garbage' => ['latest'];
        yield 'a minor that does not exist' => ['1.1'];
    }

    #[DataProvider('activations')]
    public function testTheX402ExtensionIsActivatedByEitherHeaderAndEitherUri(string $header, string $value): void
    {
        self::assertTrue(A2a::activated(self::send(self::message03(), headers: [$header => $value])));
    }

    public static function activations(): iterable
    {
        yield '0.3 header, v0.2 uri' => ['X-A2A-Extensions', A2a::EXTENSION_V02];
        yield '1.0 header, v0.2 uri' => ['A2A-Extensions', A2a::EXTENSION_V02];
        yield 'v0.1 uri of the python client' => ['X-A2A-Extensions', A2a::EXTENSION_V01];
        yield 'in a list, with spaces' => ['A2A-Extensions', 'https://example.com/ext/geo/v1 , '.A2a::EXTENSION_V02];
    }

    #[DataProvider('nonActivations')]
    public function testTheExtensionIsNotActivatedByAnythingElse(array $headers): void
    {
        self::assertFalse(A2a::activated(self::send(self::message03(), headers: $headers)));
    }

    public static function nonActivations(): iterable
    {
        yield 'no header' => [[]];
        yield 'another extension' => [['A2A-Extensions' => 'https://example.com/ext/geo/v1']];
        yield 'a prefix of the uri' => [['A2A-Extensions' => 'https://github.com/google-agentic-commerce/a2a-x402']];
        yield 'the uri inside another' => [['A2A-Extensions' => A2a::EXTENSION_V02.'/evil']];
    }

    public function testTheExtensionUrisAreTheSpecsOnes(): void
    {
        self::assertSame('https://github.com/google-agentic-commerce/a2a-x402/blob/main/spec/v0.2', A2a::EXTENSION_V02);
        self::assertSame('https://github.com/google-a2a/a2a-x402/v0.1', A2a::EXTENSION_V01);
        self::assertSame([A2a::EXTENSION_V02, A2a::EXTENSION_V01], A2a::EXTENSIONS);
    }

    // --- Methods --------------------------------------------------------------------------------------------

    #[DataProvider('methods')]
    public function testBothSpellingsOfEachMethodAreOneCall(string $wire, string $canonical, string $version): void
    {
        $params = A2a::SEND_MESSAGE === $canonical ? ['message' => A2a::V03 === $version ? self::message03() : self::message10()] : ['id' => 'task-1'];
        $call = A2a::parse(self::rpc(['jsonrpc' => '2.0', 'id' => 7, 'method' => $wire, 'params' => $params], A2a::V10 === $version ? ['A2A-Version' => '1.0'] : []));
        self::assertInstanceOf(A2aCall::class, $call);
        self::assertSame($canonical, $call->method);
        self::assertSame(7, $call->id);
        self::assertSame($version, $call->version);
    }

    public static function methods(): iterable
    {
        yield ['message/send', A2a::SEND_MESSAGE, A2a::V03];
        yield ['SendMessage', A2a::SEND_MESSAGE, A2a::V10];
        yield ['tasks/get', A2a::GET_TASK, A2a::V03];
        yield ['GetTask', A2a::GET_TASK, A2a::V10];
        yield ['tasks/cancel', A2a::CANCEL_TASK, A2a::V03];
        yield ['CancelTask', A2a::CANCEL_TASK, A2a::V10];
    }

    #[DataProvider('unsupportedMethods')]
    public function testOtherMethodsAreNotFound(string $method): void
    {
        self::assertSame(A2a::METHOD_NOT_FOUND, self::code(fn () => A2a::parse(self::rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => []]))));
    }

    public static function unsupportedMethods(): iterable
    {
        yield 'streaming is not offered' => ['message/stream'];
        yield 'push config is not offered' => ['tasks/pushNotificationConfig/set'];
        yield 'an mcp method' => ['tools/call'];
        yield 'empty' => [''];
    }

    public function testTheErrorKnowsTheCallsIdWhenItCouldBeRead(): void
    {
        try {
            A2a::parse(self::rpc(['jsonrpc' => '2.0', 'id' => 'abc', 'method' => 'nope', 'params' => []]));
            self::fail('No A2aError');
        } catch (A2aError $e) {
            self::assertSame('abc', $e->id);
            self::assertInstanceOf(X402Exception::class, $e);
        }
    }

    // --- Envelope sanitization --------------------------------------------------------------------------

    #[DataProvider('badEnvelopes')]
    public function testABadEnvelopeIsRefusedWithItsCode(string $body, int $code): void
    {
        self::assertSame($code, self::code(fn () => A2a::parse(self::rpc($body))));
    }

    public static function badEnvelopes(): iterable
    {
        yield 'not json' => ['{"jsonrpc":', A2a::PARSE_ERROR];
        yield 'empty body' => ['', A2a::PARSE_ERROR];
        yield 'a scalar' => ['42', A2a::INVALID_REQUEST];
        yield 'a batch' => ['[{"jsonrpc":"2.0","id":1,"method":"message/send","params":{}}]', A2a::INVALID_REQUEST];
        yield 'wrong jsonrpc' => ['{"jsonrpc":"1.0","id":1,"method":"message/send","params":{}}', A2a::INVALID_REQUEST];
        yield 'method not a string' => ['{"jsonrpc":"2.0","id":1,"method":5,"params":{}}', A2a::INVALID_REQUEST];
        yield 'id an object' => ['{"jsonrpc":"2.0","id":{"a":1},"method":"message/send","params":{}}', A2a::INVALID_REQUEST];
        yield 'id a float' => ['{"jsonrpc":"2.0","id":1.5,"method":"message/send","params":{}}', A2a::INVALID_REQUEST];
        yield 'params a list' => ['{"jsonrpc":"2.0","id":1,"method":"message/send","params":[1]}', A2a::INVALID_PARAMS];
        yield 'no params' => ['{"jsonrpc":"2.0","id":1,"method":"message/send"}', A2a::INVALID_PARAMS];
    }

    public function testANotificationIsRefusedAsARequestWithoutId(): void
    {
        // A2A has no notifications: a paid message without an id could never carry its task back.
        self::assertSame(A2a::INVALID_REQUEST, self::code(fn () => A2a::parse(self::rpc(['jsonrpc' => '2.0', 'method' => 'message/send', 'params' => ['message' => self::message03()]]))));
    }

    public function testABodyOverTheLimitIsRefusedBeforeItIsDecoded(): void
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'message/send', 'params' => ['message' => self::message03(['parts' => [['kind' => 'text', 'text' => str_repeat('a', A2a::MAX_BODY)]]])]]);
        self::assertSame(A2a::INVALID_REQUEST, self::code(fn () => A2a::parse(self::rpc($body))));
    }

    public function testNestingDeeperThanTheLimitIsRefused(): void
    {
        $deep = str_repeat('{"a":', A2a::MAX_DEPTH + 1).'1'.str_repeat('}', A2a::MAX_DEPTH + 1);
        $body = '{"jsonrpc":"2.0","id":1,"method":"message/send","params":{"message":{"kind":"message","role":"user","messageId":"m","parts":[{"kind":"data","data":'.$deep.'}]}}}';
        self::assertSame(A2a::INVALID_REQUEST, self::code(fn () => A2a::parse(self::rpc($body))));
    }

    public function testTheBodyIsRewoundForWhoeverReadsItNext(): void
    {
        $request = self::send(self::message03());
        A2a::parse($request);
        self::assertSame(0, $request->getBody()->tell());
    }

    // --- Messages -------------------------------------------------------------------------------------------

    public function testA03MessageIsMadeCanonical(): void
    {
        $call = A2a::parse(self::send(self::message03([
            'contextId' => 'ctx-1',
            'metadata' => ['x' => 1],
            'parts' => [
                ['kind' => 'text', 'text' => 'hi'],
                ['kind' => 'data', 'data' => ['address' => '0xabc']],
                ['kind' => 'file', 'file' => ['uri' => 'https://example.test/a.pdf', 'mimeType' => 'application/pdf', 'name' => 'a.pdf']],
                ['kind' => 'file', 'file' => ['bytes' => 'aGk=', 'mimeType' => 'text/plain']],
            ],
        ])));
        self::assertSame([
            'role' => 'user',
            'messageId' => 'm-1',
            'contextId' => 'ctx-1',
            'parts' => [
                ['text' => 'hi'],
                ['data' => ['address' => '0xabc']],
                ['url' => 'https://example.test/a.pdf', 'mediaType' => 'application/pdf', 'filename' => 'a.pdf'],
                ['raw' => 'aGk=', 'mediaType' => 'text/plain'],
            ],
            'metadata' => ['x' => 1],
        ], $call->message);
    }

    public function testA10MessageIsMadeCanonical(): void
    {
        $call = A2a::parse(self::send(self::message10([
            'taskId' => 'task-1',
            'parts' => [['text' => 'hi'], ['data' => ['n' => 2]], ['url' => 'https://example.test/a.pdf', 'mediaType' => 'application/pdf']],
        ]), 'SendMessage', headers: ['A2A-Version' => '1.0']));
        self::assertSame([
            'role' => 'user',
            'messageId' => 'm-1',
            'taskId' => 'task-1',
            'parts' => [['text' => 'hi'], ['data' => ['n' => 2]], ['url' => 'https://example.test/a.pdf', 'mediaType' => 'application/pdf']],
        ], $call->message);
    }

    public function testUnknownFieldsOfTheMessageAreDropped(): void
    {
        $call = A2a::parse(self::send(self::message03(['evil' => '<script>', 'referenceTaskIds' => ['t']])));
        self::assertArrayNotHasKey('evil', $call->message);
        self::assertArrayNotHasKey('kind', $call->message);
    }

    #[DataProvider('badMessages')]
    public function testABadMessageIsInvalidParams(array $message): void
    {
        self::assertSame(A2a::INVALID_PARAMS, self::code(fn () => A2a::parse(self::send($message))));
    }

    public static function badMessages(): iterable
    {
        $ok = self::message03();
        yield 'no parts' => [array_diff_key($ok, ['parts' => 1])];
        yield 'empty parts' => [['parts' => []] + $ok];
        yield 'parts an object' => [['parts' => ['a' => ['kind' => 'text', 'text' => 'x']]] + $ok];
        yield 'too many parts' => [['parts' => array_fill(0, A2a::MAX_PARTS + 1, ['kind' => 'text', 'text' => 'x'])] + $ok];
        yield 'text not a string' => [['parts' => [['kind' => 'text', 'text' => ['x']]]] + $ok];
        yield 'data a list' => [['parts' => [['kind' => 'data', 'data' => [1, 2]]]] + $ok];
        yield 'unknown kind' => [['parts' => [['kind' => 'video', 'text' => 'x']]] + $ok];
        yield 'a 1.0 part with two members' => [['parts' => [['text' => 'x', 'data' => ['a' => 1]]]] + $ok];
        yield 'a file url that is not http(s)' => [['parts' => [['kind' => 'file', 'file' => ['uri' => 'file:///etc/passwd']]]] + $ok];
        yield 'file bytes not base64' => [['parts' => [['kind' => 'file', 'file' => ['bytes' => '%%%']]]] + $ok];
        yield 'no messageId' => [array_diff_key($ok, ['messageId' => 1])];
        yield 'messageId not a string' => [['messageId' => 5] + $ok];
        yield 'messageId too long' => [['messageId' => str_repeat('a', A2a::MAX_ID + 1)] + $ok];
        yield 'messageId with a newline' => [['messageId' => "m\n1"] + $ok];
        yield 'taskId with a slash' => [['taskId' => '../etc'] + $ok];
        yield 'contextId empty' => [['contextId' => ''] + $ok];
        yield 'role agent' => [['role' => 'agent'] + $ok];
        yield 'role unknown' => [['role' => 'admin'] + $ok];
        yield 'metadata a list' => [['metadata' => [1]] + $ok];
        yield 'metadata a string' => [['metadata' => 'x'] + $ok];
    }

    public function testInvalidUtf8IsAParseError(): void
    {
        // json_encode cannot write it: the buyer's raw bytes, as they would arrive.
        $body = '{"jsonrpc":"2.0","id":1,"method":"message/send","params":{"message":{"kind":"message","role":"user","messageId":"m","parts":[{"kind":"text","text":"'."\xC3\x28".'"}]}}}';
        self::assertSame(A2a::PARSE_ERROR, self::code(fn () => A2a::parse(self::rpc($body))));
    }

    public function testSendMessageNeedsAMessage(): void
    {
        self::assertSame(A2a::INVALID_PARAMS, self::code(fn () => A2a::parse(self::rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'message/send', 'params' => ['message' => 'hi']]))));
    }

    #[DataProvider('badTaskIds')]
    public function testGetAndCancelNeedAValidTaskId(mixed $id): void
    {
        self::assertSame(A2a::INVALID_PARAMS, self::code(fn () => A2a::parse(self::rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tasks/get', 'params' => null === $id ? [] : ['id' => $id]]))));
    }

    public static function badTaskIds(): iterable
    {
        yield 'missing' => [null];
        yield 'a number' => [5];
        yield 'too long' => [str_repeat('a', A2a::MAX_ID + 1)];
        yield 'path traversal' => ['../../x'];
    }

    // --- Payment metadata ---------------------------------------------------------------------------------

    public function testAPaymentIsReadFromTheMessageMetadata(): void
    {
        $payload = ['x402Version' => 2, 'accepted' => ['scheme' => 'exact'], 'payload' => ['signature' => '0x']];
        $call = A2a::parse(self::send(self::message03(['taskId' => 'task-1', 'metadata' => [A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => $payload]])));
        self::assertSame(A2a::PAYMENT_SUBMITTED, A2a::paymentStatus($call->message));
        self::assertSame($payload, A2a::payment($call->message));
    }

    public function testAMessageWithoutPaymentHasNoPaymentStatus(): void
    {
        $call = A2a::parse(self::send(self::message03()));
        self::assertNull(A2a::paymentStatus($call->message));
        self::assertNull(A2a::payment($call->message));
    }

    #[DataProvider('badPaymentMetadata')]
    public function testABuyerCanOnlySubmitOrRejectAndOnlyOnATask(array $metadata, bool $task = true): void
    {
        $message = self::message03(['metadata' => $metadata] + ($task ? ['taskId' => 'task-1'] : []));
        self::assertSame(A2a::INVALID_PARAMS, self::code(fn () => A2a::paymentStatus(A2a::parse(self::send($message))->message)));
    }

    public static function badPaymentMetadata(): iterable
    {
        yield 'a buyer cannot say it is completed' => [[A2a::STATUS => A2a::PAYMENT_COMPLETED]];
        yield 'nor verified' => [[A2a::STATUS => A2a::PAYMENT_VERIFIED]];
        yield 'nor required' => [[A2a::STATUS => A2a::PAYMENT_REQUIRED]];
        yield 'unknown status' => [[A2a::STATUS => 'paid-trust-me']];
        yield 'status not a string' => [[A2a::STATUS => true]];
        yield 'submitted without payload' => [[A2a::STATUS => A2a::PAYMENT_SUBMITTED]];
        yield 'payload not an object' => [[A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => 'x']];
        yield 'payload a list' => [[A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => [1]]];
        yield 'payload without status' => [[A2a::PAYLOAD => ['x402Version' => 2]]];
        yield 'submitted without a task' => [[A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => ['x402Version' => 2]], false];
        yield 'rejected without a task' => [[A2a::STATUS => A2a::PAYMENT_REJECTED], false];
        yield 'a buyer cannot plant receipts' => [[A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => ['x402Version' => 2], A2a::RECEIPTS => [['success' => true]]]];
    }

    // --- Writing tasks and errors ---------------------------------------------------------------------------

    private static function canonicalTask(): array
    {
        return [
            'id' => 'task-1',
            'contextId' => 'ctx-1',
            'status' => [
                'state' => A2a::INPUT_REQUIRED,
                'message' => ['role' => 'agent', 'messageId' => 'a-1', 'taskId' => 'task-1', 'contextId' => 'ctx-1', 'parts' => [['text' => 'Payment is required.']], 'metadata' => [A2a::STATUS => A2a::PAYMENT_REQUIRED]],
                'timestamp' => '2030-01-01T00:00:00Z',
            ],
            'artifacts' => [['artifactId' => 'r-1', 'parts' => [['data' => ['ok' => true]], ['url' => 'https://example.test/r.pdf', 'mediaType' => 'application/pdf', 'filename' => 'r.pdf']]]],
        ];
    }

    public function testATaskIsWrittenIn03(): void
    {
        $wire = A2a::task(self::canonicalTask(), A2a::V03);
        self::assertSame('task', $wire['kind']);
        self::assertSame('input-required', $wire['status']['state']);
        self::assertSame('message', $wire['status']['message']['kind']);
        self::assertSame('agent', $wire['status']['message']['role']);
        self::assertSame(['kind' => 'text', 'text' => 'Payment is required.'], $wire['status']['message']['parts'][0]);
        self::assertSame(['kind' => 'data', 'data' => ['ok' => true]], $wire['artifacts'][0]['parts'][0]);
        self::assertSame(['kind' => 'file', 'file' => ['uri' => 'https://example.test/r.pdf', 'mimeType' => 'application/pdf', 'name' => 'r.pdf']], $wire['artifacts'][0]['parts'][1]);
        self::assertSame(A2a::PAYMENT_REQUIRED, $wire['status']['message']['metadata'][A2a::STATUS]);
    }

    public function testATaskIsWrittenIn10(): void
    {
        $wire = A2a::task(self::canonicalTask(), A2a::V10);
        self::assertArrayNotHasKey('kind', $wire);
        self::assertSame('TASK_STATE_INPUT_REQUIRED', $wire['status']['state']);
        self::assertArrayNotHasKey('kind', $wire['status']['message']);
        self::assertSame('ROLE_AGENT', $wire['status']['message']['role']);
        self::assertSame(['text' => 'Payment is required.'], $wire['status']['message']['parts'][0]);
        self::assertSame(['url' => 'https://example.test/r.pdf', 'mediaType' => 'application/pdf', 'filename' => 'r.pdf'], $wire['artifacts'][0]['parts'][1]);
    }

    #[DataProvider('states')]
    public function testEveryStateHasBothSpellingsAndReadsBack(string $canonical, string $v10): void
    {
        $task = self::canonicalTask();
        $task['status']['state'] = $canonical;
        self::assertSame($v10, A2a::task($task, A2a::V10)['status']['state']);
        self::assertSame($canonical, A2a::task($task, A2a::V03)['status']['state']);
        // A handler's answer, in either version, reads back to the canonical task.
        self::assertSame($task, A2a::readTask(A2a::task($task, A2a::V10)));
        self::assertSame($task, A2a::readTask(A2a::task($task, A2a::V03)));
    }

    public static function states(): iterable
    {
        yield [A2a::SUBMITTED, 'TASK_STATE_SUBMITTED'];
        yield [A2a::WORKING, 'TASK_STATE_WORKING'];
        yield [A2a::INPUT_REQUIRED, 'TASK_STATE_INPUT_REQUIRED'];
        yield [A2a::COMPLETED, 'TASK_STATE_COMPLETED'];
        yield [A2a::FAILED, 'TASK_STATE_FAILED'];
        yield [A2a::CANCELED, 'TASK_STATE_CANCELED'];
        yield [A2a::REJECTED, 'TASK_STATE_REJECTED'];
        yield [A2a::AUTH_REQUIRED, 'TASK_STATE_AUTH_REQUIRED'];
    }

    public function testTerminalStatesAreDeclaredAsASet(): void
    {
        self::assertSame([A2a::COMPLETED, A2a::FAILED, A2a::CANCELED, A2a::REJECTED], A2a::TERMINAL);
    }

    public function testReadingATaskWithAnUnknownStateFails(): void
    {
        $task = A2a::task(self::canonicalTask(), A2a::V03);
        $task['status']['state'] = 'paid';
        self::assertSame(A2a::INTERNAL_ERROR, self::code(fn () => A2a::readTask($task)));
    }

    public function testAnErrorIsAJsonRpcErrorWithItsId(): void
    {
        self::assertSame(['jsonrpc' => '2.0', 'id' => 'x', 'error' => ['code' => A2a::TASK_NOT_FOUND, 'message' => 'Task not found']], A2a::error('x', A2a::TASK_NOT_FOUND, 'Task not found'));
        self::assertSame(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => A2a::PARSE_ERROR, 'message' => 'Parse error', 'data' => ['reason' => 'r']]], A2a::error(null, A2a::PARSE_ERROR, 'Parse error', ['reason' => 'r']));
    }

    public function testTheErrorCodesAreTheSpecsOnes(): void
    {
        self::assertSame([-32700, -32600, -32601, -32602, -32603], [A2a::PARSE_ERROR, A2a::INVALID_REQUEST, A2a::METHOD_NOT_FOUND, A2a::INVALID_PARAMS, A2a::INTERNAL_ERROR]);
        self::assertSame([-32001, -32002, -32004, -32008, -32009], [A2a::TASK_NOT_FOUND, A2a::TASK_NOT_CANCELABLE, A2a::UNSUPPORTED_OPERATION, A2a::EXTENSION_REQUIRED, A2a::VERSION_NOT_SUPPORTED]);
    }

    public function testTheMetadataKeysAndStatusesAreTheSpecsOnes(): void
    {
        self::assertSame(['x402.payment.status', 'x402.payment.required', 'x402.payment.payload', 'x402.payment.receipts', 'x402.payment.error'], [A2a::STATUS, A2a::REQUIRED, A2a::PAYLOAD, A2a::RECEIPTS, A2a::ERROR]);
        self::assertSame(['payment-required', 'payment-submitted', 'payment-rejected', 'payment-verified', 'payment-completed', 'payment-failed'], A2a::PAYMENT_STATUSES);
    }

    public function testNewIdsAreUnguessableAndDistinct(): void
    {
        $ids = array_map(fn () => A2a::newId(), range(1, 50));
        self::assertCount(50, array_unique($ids));
        foreach ($ids as $id) {
            // 128 random bits, as a UUID v4.
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
        }
    }
}
