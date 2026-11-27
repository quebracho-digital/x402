<?php

declare(strict_types=1);

namespace Quebracho\X402;

/**
 * The agent card served at /.well-known/agent-card.json: one document that A2A 0.3 and 1.0 clients both read.
 *
 * Everything is checked when the card is built, so a typo fails at deploy and not on a request. The card says
 * the x402 extension is available and not required: a seller usually has free skills next to the priced ones.
 */
final class AgentCard
{
    /** The A2A version the card's top-level fields (`url`, `protocolVersion`, `preferredTransport`) are written for. */
    public const string PROTOCOL_VERSION = '0.3.0';
    /** The only transport this library speaks. */
    public const string BINDING = 'JSONRPC';
    /** What the card says about the x402 extension. */
    public const string EXTENSION_DESCRIPTION = 'Paid skills are charged with x402: the agent answers with a payment-required task, and the buyer pays on that task.';
    /** The fields a skill may have. */
    public const array SKILL_FIELDS = ['id', 'name', 'description', 'tags', 'examples', 'inputModes', 'outputModes'];
    /** The input and output modes of a card, unless a skill says its own. */
    public const array MODES = ['application/json', 'text/plain'];

    /**
     * @param array<mixed>          $skills           each: id, name, description, tags (a list of strings), and optionally
     *                                                examples, inputModes, outputModes; no other field
     * @param bool                  $x402             whether the card declares the x402 extension
     * @param ?array<string, mixed> $provider         who runs the agent
     * @param ?string               $documentationUrl an https URL
     * @param ?string               $iconUrl          an https URL
     *
     * @throws \InvalidArgumentException for anything the card cannot say truthfully
     */
    public function __construct(
        private readonly string $name,
        private readonly string $description,
        private readonly string $url,
        private readonly string $version,
        private readonly array $skills,
        private readonly bool $x402 = true,
        private readonly ?array $provider = null,
        private readonly ?string $documentationUrl = null,
        private readonly ?string $iconUrl = null,
    ) {
        foreach (['name' => $name, 'description' => $description, 'version' => $version] as $field => $value) {
            if ('' === trim($value)) {
                throw new \InvalidArgumentException("The agent card needs a $field.");
            }
        }
        self::https($url, 'url');
        if (null !== $documentationUrl) {
            self::https($documentationUrl, 'documentationUrl');
        }
        if (null !== $iconUrl) {
            self::https($iconUrl, 'iconUrl');
        }
        if (null !== $provider) {
            if (!is_string($provider['organization'] ?? null) || '' === trim($provider['organization'])) {
                throw new \InvalidArgumentException('The provider needs an organization.');
            }
            self::https($provider['url'] ?? null, 'provider url');
        }
        $this->checkSkills();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $extensions = [];
        if ($this->x402) {
            foreach (A2a::EXTENSIONS as $uri) {
                $extensions[] = ['uri' => $uri, 'description' => self::EXTENSION_DESCRIPTION, 'required' => false];
            }
        }
        $card = [
            'name' => $this->name,
            'description' => $this->description,
            'version' => $this->version,
            'url' => $this->url,
            'protocolVersion' => self::PROTOCOL_VERSION,
            'preferredTransport' => self::BINDING,
            'supportedInterfaces' => array_map(
                fn (string $version): array => ['url' => $this->url, 'protocolBinding' => self::BINDING, 'protocolVersion' => $version],
                [A2a::V10, A2a::V03],
            ),
            'capabilities' => ['streaming' => false, 'pushNotifications' => false, 'extensions' => $extensions],
            'defaultInputModes' => self::MODES,
            'defaultOutputModes' => self::MODES,
            'skills' => $this->skills,
        ];
        foreach (['provider' => $this->provider, 'documentationUrl' => $this->documentationUrl, 'iconUrl' => $this->iconUrl] as $field => $value) {
            if (null !== $value) {
                $card[$field] = $value;
            }
        }

        return $card;
    }

    public function json(): string
    {
        return json_encode($this->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function checkSkills(): void
    {
        if ([] === $this->skills || !array_is_list($this->skills)) {
            throw new \InvalidArgumentException('The agent card needs at least one skill, in a list.');
        }
        $seen = [];
        foreach ($this->skills as $skill) {
            if (!is_array($skill) || [] !== array_diff(array_keys($skill), self::SKILL_FIELDS)) {
                throw new \InvalidArgumentException('A skill is an array of '.implode(', ', self::SKILL_FIELDS).' and nothing else.');
            }
            if (!A2a::isId($skill['id'] ?? null) || isset($seen[$skill['id']])) {
                throw new \InvalidArgumentException('A skill needs an id of letters, digits and "_.:-", and no two share one.');
            }
            $seen[$skill['id']] = true;
            foreach (['name', 'description'] as $field) {
                if (!is_string($skill[$field] ?? null) || '' === trim($skill[$field])) {
                    throw new \InvalidArgumentException("Skill {$skill['id']} needs a $field.");
                }
            }
            if (!self::strings($skill['tags'] ?? null)) {
                throw new \InvalidArgumentException("Skill {$skill['id']}: tags are a list of strings.");
            }
            foreach (['examples', 'inputModes', 'outputModes'] as $field) {
                if (array_key_exists($field, $skill) && !self::strings($skill[$field])) {
                    throw new \InvalidArgumentException("Skill {$skill['id']}: $field is a list of strings.");
                }
            }
        }
    }

    private static function strings(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && [] === array_filter($value, static fn (mixed $v): bool => !is_string($v));
    }

    private static function https(mixed $url, string $what): void
    {
        $parts = is_string($url) ? parse_url($url) : false;
        if (false === $parts || 'https' !== ($parts['scheme'] ?? null) || '' === ($parts['host'] ?? '') || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException("The agent card's $what must be an https URL without credentials.");
        }
    }
}
