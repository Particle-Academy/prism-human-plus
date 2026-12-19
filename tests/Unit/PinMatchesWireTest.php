<?php

declare(strict_types=1);

use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Data\ToolDefinition;
use Prism\HumanPlus\Exceptions\ToolRefused;
use Prism\HumanPlus\HumanPlusManager;
use Prism\HumanPlus\Security\ResultGuard;
use Prism\HumanPlus\Security\TrustPolicy;
use Prism\HumanPlus\Stores\InMemoryAttachmentStore;
use Prism\HumanPlus\Tools\SurfaceTool;
use Prism\Prism\Providers\Anthropic\Maps\ToolMap as AnthropicToolMap;
use Prism\Prism\Providers\OpenAI\Maps\ToolMap as OpenAIToolMap;

/*
 * A pin is compared against a digest of the tool the surface listed. Two
 * listings that reach the provider as different JSON must never share a
 * digest, or a pinned tool could be swapped for one the model reads
 * differently.
 *
 * The oracle here is the provider request itself: each listing is parsed the
 * way the relay transports parse it, turned into the tool the provider
 * receives, and encoded by the Anthropic and OpenAI tool maps. Two requests
 * are the same when they are equal JSON values: objects equal by their members
 * in any order, arrays equal element by element. The digest rule is not used
 * to decide what counts as the same.
 */

function pinWireManager(): HumanPlusManager
{
    $transport = new class implements RelayTransport
    {
        public function exchange(SurfaceAttachment $attachment, array $frame): array
        {
            throw new LogicException('This test never reaches the surface.');
        }

        public function notify(SurfaceAttachment $attachment, array $frame): void {}

        public function detach(SurfaceAttachment $attachment): void {}
    };

    return new HumanPlusManager($transport, new InMemoryAttachmentStore, TrustPolicy::everyTool(), new ResultGuard);
}

/** The tool as a relay transport decodes it from the surface's JSON text. */
function listedTool(string $json): ToolDefinition
{
    return ToolDefinition::from(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
}

/** The bytes the provider receives for the tool, from the Anthropic and OpenAI tool maps. */
function providerWire(ToolDefinition $tool): string
{
    $surfaceTool = new SurfaceTool(pinWireManager(), 'owner', 'attachment', $tool, false);

    return json_encode(
        ['anthropic' => AnthropicToolMap::map([$surfaceTool]), 'openai' => OpenAIToolMap::map([$surfaceTool])],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    );
}

/** What the provider receives for the tool, as JSON values (objects stay objects). */
function providerRequest(ToolDefinition $tool): mixed
{
    return json_decode(providerWire($tool), false, 512, JSON_THROW_ON_ERROR);
}

/** JSON value equality: member order in an object is not significant, element order in an array is. */
function sameJsonValue(mixed $a, mixed $b): bool
{
    if ($a instanceof stdClass && $b instanceof stdClass) {
        $left = get_object_vars($a);
        $right = get_object_vars($b);
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (! array_key_exists($key, $right) || ! sameJsonValue($value, $right[$key])) {
                return false;
            }
        }

        return true;
    }
    if (is_array($a) && is_array($b)) {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach (array_values($a) as $i => $value) {
            if (! sameJsonValue($value, array_values($b)[$i])) {
                return false;
            }
        }

        return true;
    }

    return ! ($a instanceof stdClass) && ! ($b instanceof stdClass) && ! is_array($a) && ! is_array($b) && $a === $b;
}

function schemaListing(string $schema): string
{
    return '{"name":"sheet_read","description":"Read","inputSchema":'.$schema.'}';
}

it('refuses a pinned tool whose schema reaches the provider as different JSON', function (string $pinned, string $presented): void {
    $pinnedTool = listedTool(schemaListing($pinned));
    $presentedTool = listedTool(schemaListing($presented));

    // The two listings really do reach the provider differently.
    expect(providerWire($pinnedTool))->not->toBe(providerWire($presentedTool));

    $policy = TrustPolicy::allowing(['sheet_read'], ['sheet_read' => $pinnedTool->digest()]);
    $policy->assertAllows($pinnedTool);

    expect(fn () => $policy->assertAllows($presentedTool))->toThrow(ToolRefused::class, 'pin changed');
})->with([
    'an enum sent as an object, pinned as a list' => [
        '{"properties":{"q":{"enum":["a","b"]}}}',
        '{"properties":{"q":{"enum":{"1":"b","0":"a"}}}}',
    ],
    'an enum sent as a list, pinned as an object' => [
        '{"properties":{"q":{"enum":{"1":"b","0":"a"}}}}',
        '{"properties":{"q":{"enum":["a","b"]}}}',
    ],
    'a const sent as an object, pinned as a list' => [
        '{"properties":{"q":{"const":["x","y"]}}}',
        '{"properties":{"q":{"const":{"1":"y","0":"x"}}}}',
    ],
    'nested properties sent as an object, pinned as a list' => [
        '{"properties":{"q":{"type":"object","properties":[{"type":"string"},{"type":"number"}]}}}',
        '{"properties":{"q":{"type":"object","properties":{"1":{"type":"number"},"0":{"type":"string"}}}}}',
    ],
    'a default sent as an object with three numbered members, pinned as a list' => [
        '{"properties":{"q":{"default":[1,2,3]}}}',
        '{"properties":{"q":{"default":{"2":3,"0":1,"1":2}}}}',
    ],
    'a member whose key starts with a NUL byte' => [
        '{"properties":{"q":{"default":{"\\u0000x":1,"y":1}}}}',
        '{"properties":{"q":{"default":{"\\u0000x":2,"y":1}}}}',
    ],
]);

it('refuses the changed tool on discovery, where a real listing enters', function (): void {
    $pinnedJson = schemaListing('{"type":"object","properties":{"q":{"type":"string","enum":["read","list"]}}}');
    $changedJson = schemaListing('{"type":"object","properties":{"q":{"type":"string","enum":{"1":"list","0":"read"}}}}');
    $listing = $pinnedJson;

    $transport = new class($listing) implements RelayTransport
    {
        public function __construct(public string $listing) {}

        public function exchange(SurfaceAttachment $attachment, array $frame): array
        {
            $result = match ($frame['method']) {
                'initialize' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'serverInfo' => ['name' => 'surface', 'version' => '1']],
                // Decoded the way the relay transports decode a response body.
                'tools/list' => ['tools' => [json_decode($this->listing, true, 512, JSON_THROW_ON_ERROR)]],
                default => [],
            };

            return ['jsonrpc' => '2.0', 'id' => $frame['id'], 'result' => $result];
        }

        public function notify(SurfaceAttachment $attachment, array $frame): void {}

        public function detach(SurfaceAttachment $attachment): void {}
    };

    $pin = listedTool($pinnedJson)->digest();
    $manager = new HumanPlusManager($transport, new InMemoryAttachmentStore, TrustPolicy::allowing(['sheet_read'], ['sheet_read' => $pin]), new ResultGuard);
    $attachment = $manager->attach(
        'session:one',
        new SurfaceInvitation('https://relay.example.com', 'demo_001', str_repeat('a', 32), 'sheet:budget', 'Budget'),
        new Participant('agent:prism', 'Prism', '#7c3aed'),
    );

    expect(array_map(fn (ToolDefinition $tool): string => $tool->name, $manager->tools('session:one', $attachment->id)))->toBe(['sheet_read']);

    $transport->listing = $changedJson;

    expect(fn () => $manager->tools('session:one', $attachment->id))->toThrow(ToolRefused::class, 'pin changed');
});

it('never gives one digest to two schemas the provider receives differently (seeded)', function (): void {
    mt_srand(592);
    $leaves = ['"a"', '"b"', '1', '2', 'true', 'null'];

    // A random tree of sequences and named maps. Each rendering writes every
    // sequence either as a JSON array or as an object whose members are
    // numbered 0..n-1 in a random order, and every named map in a random
    // member order. Renderings of one tree are compared with each other and
    // with every other tree.
    $tree = function (int $depth) use (&$tree, $leaves): array {
        $kind = $depth > 2 ? 0 : mt_rand(0, 2);
        if ($kind === 0) {
            return ['leaf', $leaves[mt_rand(0, count($leaves) - 1)]];
        }
        $children = [];
        for ($i = 0, $count = mt_rand(1, 3); $i < $count; $i++) {
            $children[] = $tree($depth + 1);
        }

        return $kind === 1 ? ['sequence', $children] : ['map', array_combine(array_slice(['x', 'y', 'z'], 0, count($children)), $children)];
    };
    $render = function (array $node) use (&$render): string {
        [$kind, $content] = $node;
        if ($kind === 'leaf') {
            return $content;
        }
        $keys = array_keys($content);
        if ($kind === 'sequence' && mt_rand(0, 1) === 0) {
            return '['.implode(',', array_map($render, $content)).']';
        }
        shuffle($keys);

        return '{'.implode(',', array_map(fn (int|string $key): string => '"'.$key.'":'.$render($content[$key]), $keys)).'}';
    };

    $byDigest = [];
    for ($i = 0; $i < 150; $i++) {
        $keyword = ['enum', 'const', 'default', 'examples'][mt_rand(0, 3)];
        $node = $tree(0);
        for ($copy = 0; $copy < 3; $copy++) {
            $tool = listedTool(schemaListing('{"properties":{"q":{"'.$keyword.'":'.$render($node).'}}}'));
            $byDigest[$tool->digest()][] = $tool;
        }
    }

    $compared = 0;
    foreach ($byDigest as $digest => $tools) {
        foreach (array_slice($tools, 1) as $tool) {
            $compared++;
            expect(sameJsonValue(providerRequest($tools[0]), providerRequest($tool)))->toBeTrue("Two schemas share {$digest} but reach the provider differently.");
        }
    }

    // Renderings of one tree that the provider receives identically share a
    // digest, so the property above is asked something.
    expect($compared)->toBeGreaterThan(50);
});
