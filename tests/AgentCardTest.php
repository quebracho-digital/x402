<?php

declare(strict_types=1);

namespace Quebracho\X402\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quebracho\X402\A2a;
use Quebracho\X402\AgentCard;

/**
 * The agent card at /.well-known/agent-card.json, readable by A2A 0.3 and 1.0 clients at once.
 */
final class AgentCardTest extends TestCase
{
    private static function skill(array $extra = []): array
    {
        return $extra + ['id' => 'sellercheck', 'name' => 'Seller check', 'description' => 'Checks a seller wallet.', 'tags' => ['x402', 'wallet']];
    }

    private static function card(array $skills = [], array $extra = []): AgentCard
    {
        return new AgentCard(...$extra + [
            'name' => 'Ombú',
            'description' => 'A marketplace of agent services.',
            'url' => 'https://ombu.example/a2a',
            'version' => '1.2.0',
            'skills' => $skills ?: [self::skill()],
        ]);
    }

    public function testTheRequiredFieldsOfBothVersionsArePresent(): void
    {
        $card = self::card()->toArray();
        foreach (['name', 'description', 'version', 'capabilities', 'defaultInputModes', 'defaultOutputModes', 'skills', 'supportedInterfaces', 'url', 'protocolVersion', 'preferredTransport'] as $field) {
            self::assertArrayHasKey($field, $card, $field);
        }
        self::assertSame('https://ombu.example/a2a', $card['url']);
        self::assertSame('0.3.0', $card['protocolVersion']);
        self::assertSame('JSONRPC', $card['preferredTransport']);
        self::assertSame([
            ['url' => 'https://ombu.example/a2a', 'protocolBinding' => 'JSONRPC', 'protocolVersion' => A2a::V10],
            ['url' => 'https://ombu.example/a2a', 'protocolBinding' => 'JSONRPC', 'protocolVersion' => A2a::V03],
        ], $card['supportedInterfaces']);
    }

    public function testItDeclaresBothX402UrisNotRequiredSinceSomeSkillsAreFree(): void
    {
        $card = self::card()->toArray();
        self::assertFalse($card['capabilities']['streaming']);
        self::assertFalse($card['capabilities']['pushNotifications']);
        self::assertSame(A2a::EXTENSIONS, array_column($card['capabilities']['extensions'], 'uri'));
        foreach ($card['capabilities']['extensions'] as $extension) {
            self::assertFalse($extension['required']);
            self::assertNotSame('', $extension['description']);
        }
    }

    public function testWithoutX402NoExtensionIsDeclared(): void
    {
        self::assertSame([], self::card(extra: ['x402' => false])->toArray()['capabilities']['extensions']);
    }

    public function testSkillsKeepTheirFieldsAndTheDefaultModes(): void
    {
        $card = self::card([self::skill(['examples' => ['Check 0xabc'], 'inputModes' => ['application/json']])])->toArray();
        self::assertSame(self::skill(['examples' => ['Check 0xabc'], 'inputModes' => ['application/json']]), $card['skills'][0]);
        self::assertSame(['application/json', 'text/plain'], $card['defaultInputModes']);
        self::assertSame(['application/json', 'text/plain'], $card['defaultOutputModes']);
    }

    public function testOptionalFieldsAppearOnlyWhenGiven(): void
    {
        $bare = self::card()->toArray();
        foreach (['provider', 'documentationUrl', 'iconUrl'] as $field) {
            self::assertArrayNotHasKey($field, $bare);
        }
        $full = self::card(extra: ['provider' => ['organization' => 'Quebracho', 'url' => 'https://quebracho.digital'], 'documentationUrl' => 'https://ombu.example/docs', 'iconUrl' => 'https://ombu.example/icon.png'])->toArray();
        self::assertSame(['organization' => 'Quebracho', 'url' => 'https://quebracho.digital'], $full['provider']);
        self::assertSame('https://ombu.example/docs', $full['documentationUrl']);
    }

    public function testTheJsonIsStableAndUnescapedForSlashes(): void
    {
        $json = self::card()->json();
        self::assertSame(self::card()->toArray(), json_decode($json, true));
        self::assertStringContainsString('https://ombu.example/a2a', $json);
    }

    #[DataProvider('badCards')]
    public function testABadCardFailsWhenItIsBuiltNotOnARequest(array $extra): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::card(extra: $extra);
    }

    public static function badCards(): iterable
    {
        yield 'empty name' => [['name' => ' ']];
        yield 'empty description' => [['description' => '']];
        yield 'http url' => [['url' => 'http://ombu.example/a2a']];
        yield 'relative url' => [['url' => '/a2a']];
        yield 'url with credentials' => [['url' => 'https://user:pass@ombu.example/a2a']];
        yield 'empty version' => [['version' => '']];
        yield 'no skills' => [['skills' => []]];
        yield 'http documentation' => [['documentationUrl' => 'javascript:alert(1)']];
        yield 'http icon' => [['iconUrl' => 'data:image/png;base64,AAAA']];
        yield 'provider without organization' => [['provider' => ['url' => 'https://q.example']]];
    }

    #[DataProvider('badSkills')]
    public function testABadSkillFailsWhenTheCardIsBuilt(array $skills): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AgentCard('Ombú', 'Market.', 'https://ombu.example/a2a', '1.0.0', $skills);
    }

    public static function badSkills(): iterable
    {
        yield 'no id' => [[array_diff_key(self::skill(), ['id' => 1])]];
        yield 'id with spaces' => [[self::skill(['id' => 'seller check'])]];
        yield 'id too long' => [[self::skill(['id' => str_repeat('a', A2a::MAX_ID + 1)])]];
        yield 'two skills, one id' => [[self::skill(), self::skill()]];
        yield 'no name' => [[self::skill(['name' => ''])]];
        yield 'no description' => [[array_diff_key(self::skill(), ['description' => 1])]];
        yield 'tags not strings' => [[self::skill(['tags' => [1]])]];
        yield 'tags an object' => [[self::skill(['tags' => ['a' => 'b']])]];
        yield 'examples not strings' => [[self::skill(['examples' => [['x']]])]];
        yield 'unknown field' => [[self::skill(['price' => '1'])]];
        yield 'not an array' => [['sellercheck']];
    }
}
