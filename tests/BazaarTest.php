<?php

declare(strict_types=1);

namespace Quebracho\X402\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quebracho\X402\Bazaar;

/**
 * The bazaar extension: info is an example call, schema a JSON Schema (draft 2020-12, nothing external) that
 * info fits. A discovery that reads a 402 whose info breaks its schema rejects it (x402-conformance P9), so
 * every builder's output is checked against itself here, the way JSON prints it.
 */
final class BazaarTest extends TestCase
{
    private const TEXT = ['type' => 'object', 'properties' => ['text' => ['type' => 'string', 'minLength' => 1]], 'required' => ['text']];

    /** @return iterable<string, array{array}> */
    public static function extensions(): iterable
    {
        yield 'POST with its example' => [Bazaar::http('POST', self::TEXT, ['text' => 'hello'])];
        yield 'POST without example' => [Bazaar::http('POST', self::TEXT)];
        yield 'POST with an example that does not fit' => [Bazaar::http('POST', self::TEXT, ['words' => 'hello'])];
        yield 'POST with nothing' => [Bazaar::http('POST')];
        yield 'POST with an example and no schema' => [Bazaar::http('POST', example: ['url' => 'https://example.com'])];
        yield 'POST of text with an object for an example' => [Bazaar::http('POST', example: ['a' => 1], bodyType: 'text')];
        yield 'POST of text' => [Bazaar::http('POST', bodyType: 'text')];
        yield 'GET with parameters' => [Bazaar::http('GET', ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]], ['q' => 'acme'])];
        yield 'GET described, no example' => [Bazaar::http('GET', ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]])];
        yield 'an empty object schema' => [Bazaar::http('POST', ['type' => 'object', 'properties' => []], [])];
        yield 'a markdown answer' => [Bazaar::http('GET', outputType: 'text', outputFormat: 'markdown', outputExample: '# Title')];
        yield 'a JSON answer' => [Bazaar::http('POST', output: ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']]], outputExample: ['ok' => true])];
        yield 'an MCP tool' => [Bazaar::mcp('ping', ['type' => 'object', 'properties' => []], 'Answers pong', [], 'streamable-http')];
        yield 'an MCP tool whose example does not fit' => [Bazaar::mcp('echo', self::TEXT, example: ['text' => ''])];
    }

    #[DataProvider('extensions')]
    public function testInfoFitsItsOwnSchema(array $extension): void
    {
        $printed = json_decode(json_encode($extension, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR);
        $schema = json_decode(json_encode($extension['bazaar']['schema'], \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(Bazaar::DRAFT, $schema['$schema']);
        self::assertTrue(Bazaar::fits($printed->bazaar->info, $schema));
        self::assertStringNotContainsString('$ref', json_encode($schema, \JSON_THROW_ON_ERROR));
        self::assertContains($printed->bazaar->info->input->type, ['http', 'mcp']);
    }

    public function testABodyMethodShowsTheSellersSchemaAndExample(): void
    {
        $bazaar = Bazaar::http('post', self::TEXT, ['text' => 'hello'])['bazaar'];

        self::assertSame(['type' => 'http', 'method' => 'POST', 'bodyType' => 'json', 'body' => ['text' => 'hello']], $bazaar['info']['input']);
        self::assertSame(self::TEXT, $bazaar['schema']['properties']['input']['properties']['body']);
    }

    public function testAnExampleThatBreaksItsSchemaSaysLessInsteadOfLying(): void
    {
        $bazaar = Bazaar::http('POST', self::TEXT, ['text' => ''])['bazaar'];

        self::assertSame('{}', json_encode($bazaar['info']['input']['body']));
        self::assertSame(['type' => 'object'], $bazaar['schema']['properties']['input']['properties']['body']);
    }

    public function testASchemaThatPointsElsewhereIsNotPublished(): void
    {
        $bazaar = Bazaar::http('POST', ['$ref' => 'https://example.com/input.json'], ['a' => 1])['bazaar'];

        self::assertSame(['type' => 'object'], $bazaar['schema']['properties']['input']['properties']['body']);
    }

    public function testTheSellersOwnSchemaKeywordsStayOut(): void
    {
        $input = ['$schema' => 'http://json-schema.org/draft-07/schema#', '$id' => 'urn:x', ...self::TEXT];
        $body = Bazaar::http('POST', $input, ['text' => 'hi'])['bazaar']['schema']['properties']['input']['properties']['body'];

        self::assertSame(self::TEXT, $body);
    }

    public function testQueryParametersGoInInfoForAGet(): void
    {
        $info = Bazaar::http('GET', ['type' => 'object'], ['q' => 'acme'])['bazaar']['info'];

        self::assertSame(['type' => 'http', 'method' => 'GET', 'queryParams' => ['q' => 'acme']], $info['input']);
        self::assertSame(['type' => 'json'], $info['output']);
    }

    public function testAnMcpToolIsNamedAsToolsCallNamesIt(): void
    {
        $input = Bazaar::mcp('echo', self::TEXT, 'Echoes', ['text' => 'hi'])['bazaar']['info']['input'];

        self::assertSame(['type' => 'mcp', 'toolName' => 'echo', 'inputSchema' => self::TEXT, 'description' => 'Echoes', 'example' => ['text' => 'hi']], $input);
    }

    public function testAnUnknownMethodIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Bazaar::http('TRACE');
    }

    /** @return iterable<string, array{mixed, array, bool}> */
    public static function values(): iterable
    {
        $listing = ['type' => 'object', 'properties' => ['listing' => ['type' => ['string', 'integer']], 'budget' => ['type' => 'number', 'exclusiveMinimum' => 0]], 'required' => ['listing']];
        yield 'required present' => [['listing' => 1, 'budget' => 0.05], $listing, true];
        yield 'bound broken' => [['listing' => 1, 'budget' => 0], $listing, false];
        yield 'required missing' => [['budget' => 1], $listing, false];
        yield 'a type among several' => [['listing' => 'acme'], $listing, true];
        yield 'items within bounds' => [[1, 45], ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 45], 'maxItems' => 8], true];
        yield 'an item out of bounds' => [[0], ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]], false];
        yield 'enum' => ['ar', ['type' => 'string', 'enum' => ['ar', 'us']], true];
        yield 'not in enum' => ['uy', ['type' => 'string', 'enum' => ['ar', 'us']], false];
        yield 'pattern' => ['2026-12-15', ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$'], true];
        yield 'no additional properties' => [['a' => 1, 'b' => 2], ['type' => 'object', 'properties' => ['a' => true], 'additionalProperties' => false], false];
        yield 'an integer is a whole number' => [2.0, ['type' => 'integer'], true];
        yield 'not an integer' => [2.5, ['type' => 'integer'], false];
        yield 'anyOf' => ['x', ['anyOf' => [['type' => 'integer'], ['type' => 'string']]], true];
        yield 'a $ref never fits' => [[], ['$ref' => '#/$defs/x'], false];
        yield 'an empty array as an object' => [[], ['type' => 'object', 'required' => ['a']], false];
    }

    #[DataProvider('values')]
    public function testFitsKnowsTheKeywordsASellerUses(mixed $value, array $schema, bool $fits): void
    {
        self::assertSame($fits, Bazaar::fits($value, $schema));
    }

    /** @return iterable<string, array{array|bool|\stdClass}> */
    public static function brokenSchemas(): iterable
    {
        yield 'allOf is a string' => [['type' => 'object', 'allOf' => 'x']];
        yield 'anyOf is a string' => [['anyOf' => 'x']];
        yield 'oneOf is a number' => [['oneOf' => 3]];
        yield 'not is a string' => [['not' => 'x']];
    }

    /** A seller's schema is configuration: a bad one must not throw out of a paid route (audit, 2026-12-15). */
    #[DataProvider('brokenSchemas')]
    public function testABrokenSchemaIsNotAMatchAndNeverThrows(array|bool|\stdClass $schema): void
    {
        self::assertFalse(Bazaar::fits(['a' => 1], $schema));
    }

    public function testBuildingWithABrokenSchemaNeverThrows(): void
    {
        $bazaar = Bazaar::http('GET', ['type' => 'object', 'allOf' => 'x'], ['a' => 1]);

        self::assertArrayHasKey('bazaar', $bazaar);
        self::assertSame(Bazaar::DRAFT, $bazaar['bazaar']['schema']['$schema']);
    }

    public function testAPatternWithABraceStillMatches(): void
    {
        self::assertTrue(Bazaar::fits('a}', ['type' => 'string', 'pattern' => 'a}']));
        self::assertTrue(Bazaar::fits('x/y', ['type' => 'string', 'pattern' => '^x/y$']));
        self::assertFalse(Bazaar::fits('b', ['type' => 'string', 'pattern' => 'a}']));
    }

    public function testAPatternWithAnEscapedHashStillMatches(): void
    {
        self::assertTrue(Bazaar::fits('a#b', ['type' => 'string', 'pattern' => 'a\\#b']));
        self::assertTrue(Bazaar::fits('a#b', ['type' => 'string', 'pattern' => 'a#b']));
        self::assertTrue(Bazaar::fits('abc', ['type' => 'string', 'pattern' => '^[^#]+$']));
        self::assertFalse(Bazaar::fits('a', ['type' => 'string', 'pattern' => "a\x01"]));
    }

    public function testAPatternThatIsNotARegexIsNotAMatchAndNeverThrows(): void
    {
        self::assertFalse(Bazaar::fits('a', ['type' => 'string', 'pattern' => '(']));
    }

    public function testAnMcpToolWithNoInputSchemaStillPublishesAnObject(): void
    {
        $input = json_decode(json_encode(Bazaar::mcp('ping', [])['bazaar']['info']['input']['inputSchema']), true);

        self::assertSame('object', $input['type']);
    }

    /** A `required` entry that is not a name is skipped, never used as an array key (audit, 2026-12-15). */
    public function testARequiredEntryThatIsNotANameNeverThrows(): void
    {
        self::assertIsBool(Bazaar::fits(['a' => 1], ['required' => [['a']]]));
    }
}
