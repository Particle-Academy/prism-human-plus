<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Data;

use UnexpectedValueException;

final readonly class ToolDefinition
{
    /** @param array<string, mixed> $inputSchema */
    public function __construct(public string $name, public string $description, public array $inputSchema) {}

    /** @param array<string, mixed> $value */
    public static function from(array $value): self
    {
        if (! is_string($value['name'] ?? null) || trim($value['name']) === '') {
            throw new UnexpectedValueException('Human+ surface returned a tool without a usable name.');
        }
        $schema = $value['inputSchema'] ?? [];
        if (! is_array($schema)) {
            throw new UnexpectedValueException('Human+ surface returned a malformed tool schema.');
        }

        return new self($value['name'], is_string($value['description'] ?? null) ? $value['description'] : '', $schema);
    }

    public function digest(): string
    {
        return 'sha256:'.substr(hash('sha256', self::canonical(['name' => $this->name, 'description' => $this->description, 'inputSchema' => $this->inputSchema])), 0, 32);
    }

    /**
     * The canonical JSON the digest is taken over: the members of every object
     * in key order, the elements of every array in their own order, each value
     * written as json_encode() writes it.
     *
     * An object stays an object. A decoded map whose keys are the numbers
     * 0..n-1 in another order reaches the provider as a JSON object, so sorting
     * it must not turn it into the JSON array with the same values. Written out
     * member by member, because every key is kept: casting the map to an object
     * would let json_encode() skip a key that starts with a NUL byte.
     */
    private static function canonical(mixed $value): string
    {
        if (! is_array($value)) {
            return json_encode($value, self::FLAGS);
        }
        if (array_is_list($value)) {
            return '['.implode(',', array_map(self::canonical(...), $value)).']';
        }
        ksort($value);
        $members = [];
        foreach ($value as $key => $member) {
            $members[] = json_encode((string) $key, self::FLAGS).':'.self::canonical($member);
        }

        return '{'.implode(',', $members).'}';
    }

    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
}
