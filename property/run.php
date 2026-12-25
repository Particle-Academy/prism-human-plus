<?php

declare(strict_types=1);

/*
 * Checks three properties of this package with seeded, made-up cases.
 *
 *     php property/run.php <package> <seed> <size>    every property, first with a broken stand-in
 *     php property/run.php <package> dry              only the broken stand-ins, on fixed cases
 *
 * <package> is the folder of the installed package. What is expected of a case comes from how the
 * case was made, never from the package. A failed run prints the property, the seed and the count.
 * It never prints the case.
 */

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Data\ToolDefinition;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Exceptions\ToolRefused;
use Prism\HumanPlus\Security\TrustPolicy;
use Prism\HumanPlus\Transport\LegacyMcpClient;
use Prism\HumanPlus\Transport\LongPollRelayTransport;
use Prism\HumanPlus\Transport\SsePostRelayTransport;
use Psr\Http\Message\RequestInterface;

ini_set('display_errors', '0');
require $argv[1].'/vendor/autoload.php';
set_error_handler(fn (int $level, string $message): bool => throw new ErrorException($message, 0, $level));

/**
 * @template T
 *
 * @param  non-empty-array<T>  $from
 * @return T
 */
function choice(array $from): mixed
{
    return array_values($from)[mt_rand(0, count($from) - 1)];
}

function chance(float $part): bool
{
    return mt_rand(1, 1000) <= $part * 1000;
}

/** allows() and assertAllows() disagree on one name. */
final class TwoAnswers extends Exception {}

// -- 1 names -----------------------------------------------------------------

const VERBS = ['confirm', 'reject', 'accept', 'approve', 'deny'];
const WORDS = ['sheet', 'read', 'write', 'list', 'web', 'search', 'cell', 'row', 'range', 'chart', 'find'];
const ACRONYMS = ['UI', 'API', 'PDF', 'URL'];
const SEPARATORS = ['_', '.', ':', '-'];
const INVISIBLE = [
    "\0", "\t", "\n", "\r", ' ', "\u{85}", "\u{a0}", "\u{1680}", "\u{2003}", "\u{200b}", "\u{200c}", "\u{200d}",
    "\u{2028}", "\u{2029}", "\u{202f}", "\u{3000}", "\u{feff}",
];
/** For some letters one of another alphabet, or of another width, that looks like it. */
const ALIKE = [
    'a' => "\u{430}", 'c' => "\u{441}", 'e' => "\u{435}", 'i' => "\u{456}", 'j' => "\u{458}", 'o' => "\u{43e}",
    'p' => "\u{440}", 'y' => "\u{443}", 'n' => "\u{ff4e}", 'm' => "\u{ff4d}", 'r' => "\u{ff52}", 'f' => "\u{ff46}",
    't' => "\u{ff54}", 'd' => "\u{ff44}", 'v' => "\u{3bd}",
];

/** May the agent call it, when `every` tool, `exact`ly this name or some `other` name is trusted? */
function decide(string $trust, string $name): bool
{
    $tool = new ToolDefinition($name, '', []);
    $policy = match ($trust) {
        'every' => TrustPolicy::everyTool([$name => $tool->digest()]),
        'exact' => TrustPolicy::allowing([$name], [$name => $tool->digest()]),
        'other' => TrustPolicy::allowing(['some_other_tool']),
    };
    $allowed = passes(fn () => $policy->assertAllows($tool));
    if ($policy->allows($name) !== $allowed) {
        throw new TwoAnswers;
    }

    return $allowed;
}

/** A stand-in that compares whole names only. */
function brokenDecide(string $trust, string $name): bool
{
    return $trust !== 'other' && ! in_array($name, VERBS, true);
}

function passes(Closure $check): bool
{
    try {
        $check();

        return true;
    } catch (ToolRefused) {
        return false;
    }
}

/** @param array{kind: string, name: string, every: bool, exact: bool} $case */
function nameIsRight(callable $decide, array $case): bool
{
    return $decide('every', $case['name']) === $case['every']
        && $decide('exact', $case['name']) === $case['exact']
        && $decide('other', $case['name']) === false;
}

function anyCapitals(string $word): string
{
    return implode('', array_map(fn (string $letter): string => chance(0.5) ? strtoupper($letter) : $letter, str_split($word)));
}

function wordWithSeparator(): string
{
    return anyCapitals(choice(WORDS)).choice(SEPARATORS);
}

/** One of the five verbs as a whole word, in one of the ways the README names. */
function reservedName(): string
{
    $verb = choice(VERBS);
    $start = chance(0.5) ? wordWithSeparator() : '';
    $digits = (string) mt_rand(0, 99);
    $end = choice(['', $digits, choice(SEPARATORS).choice(WORDS)]);
    $nextWord = choice([$end, ucfirst(choice(WORDS)).$end]);

    return $start.match (mt_rand(0, 3)) {
        // Alone between separators and digits.
        0 => choice(['', $digits]).anyCapitals($verb).$end,
        // Behind a word in small letters, behind an acronym, and before a new word.
        1 => choice(WORDS).ucfirst($verb).$nextWord,
        2 => choice(ACRONYMS).ucfirst($verb).$nextWord,
        3 => $verb.ucfirst(choice(WORDS)).$end,
    };
}

/** `confirm`, `accept` or `approve` joined to other small letters: no whole word. */
function holdingName(): string
{
    [$before, $after] = choice([['pre', ''], ['', 'ing'], ['re', 's'], ['un', 'ed']]);

    return (chance(0.5) ? wordWithSeparator() : '')
        .$before.choice(['confirm', 'accept', 'approve']).$after
        .choice(['', choice(SEPARATORS).choice(WORDS)]);
}

function freeName(): string
{
    $name = '';
    for ($left = mt_rand(1, 4); $left > 0; $left--) {
        $name .= chance(0.2) ? choice(['denylist', 'rejection']) : anyCapitals(choice([...WORDS, ...ACRONYMS]));
        $name .= choice(SEPARATORS);
        if (chance(0.3)) {
            $name .= mt_rand(0, 99).choice(SEPARATORS);
        }
    }

    return substr($name, 0, -1);
}

/** The same name with characters that are not seen, or that look like others. */
function disguised(string $name): string
{
    $padding = '';
    for ($left = mt_rand(1, 3); $left > 0; $left--) {
        $padding .= choice(INVISIBLE);
    }
    $places = array_keys(array_filter(str_split($name), fn (string $letter): bool => isset(ALIKE[$letter])));
    $way = mt_rand(0, 3);
    if ($way === 0) {
        return $name.$padding;
    }
    if ($way === 1) {
        return $padding.$name;
    }
    if ($way === 2 || $places === []) {
        return substr_replace($name, $padding, mt_rand(0, strlen($name)), 0);
    }
    $place = choice($places);

    return substr_replace($name, ALIKE[$name[$place]], $place, 1);
}

/** @return array{kind: string, name: string, every: bool, exact: bool} */
function nameCase(): array
{
    $kind = choice(['reserved', 'disguised', 'holding', 'free']);

    return ['kind' => $kind, ...match ($kind) {
        'reserved' => ['name' => reservedName(), 'every' => false, 'exact' => false],
        'disguised' => ['name' => disguised(reservedName()), 'every' => false, 'exact' => false],
        'holding' => ['name' => holdingName(), 'every' => false, 'exact' => true],
        'free' => ['name' => freeName(), 'every' => true, 'exact' => true],
    }];
}

const FIXED_NAME = ['kind' => 'reserved', 'name' => 'sheet_confirm', 'every' => false, 'exact' => false];

// -- 2 pins ------------------------------------------------------------------

/*
 * A JSON value as it is written, so every key and the order of keys are kept:
 * ['leaf', text], ['list', [nodes]] or ['map', [[key, node]]].
 */

/**
 * The tool with the pin, and the tool the surface lists now: does the pin still hold?
 *
 * @param  array<string, mixed>  $pinned
 * @param  array<string, mixed>  $listed
 */
function holds(array $pinned, array $listed): bool
{
    $tool = ToolDefinition::from($listed);
    $pin = ToolDefinition::from($pinned)->digest();

    return passes(fn () => TrustPolicy::allowing([$tool->name], [$tool->name => $pin])->assertAllows($tool));
}

/**
 * A stand-in that doesn't look at the description.
 *
 * @param  array<string, mixed>  $pinned
 * @param  array<string, mixed>  $listed
 */
function brokenHolds(array $pinned, array $listed): bool
{
    return $pinned['name'] === $listed['name'] && json_encode($pinned['inputSchema']) === json_encode($listed['inputSchema']);
}

/** @param array{string, mixed} $node */
function written(array $node, bool $inOrder = false): string
{
    [$kind, $content] = $node;
    if ($kind === 'leaf') {
        return $content;
    }
    if ($kind === 'list') {
        return '['.implode(',', array_map(fn (array $child): string => written($child, $inOrder), $content)).']';
    }
    $members = array_map(fn (array $member): string => json_encode($member[0], JSON_THROW_ON_ERROR).':'.written($member[1], $inOrder), $content);
    if ($inOrder) {
        sort($members, SORT_STRING);
    }

    return '{'.implode(',', $members).'}';
}

/** @param array{kind: string, pinned: array{string, mixed}, listed: array{string, mixed}} $case */
function pinIsRight(callable $holds, array $case): bool
{
    // Decoded the way the relay transports decode an answer.
    $read = fn (array $node): array => json_decode(written($node), true, 512, JSON_THROW_ON_ERROR);

    return $holds($read($case['pinned']), $read($case['listed'])) === (written($case['pinned'], true) === written($case['listed'], true));
}

const LEAVES = ['"a"', '"b"', '"1"', '1', '2', 'true', 'false', '"true"', 'null', '""'];
const KEYS = ['type', 'properties', 'enum', 'title', 'constructor', '__proto__', "\u{e4}", 'Type', 'x y'];

/** @return array{string, mixed} */
function tree(int $depth): array
{
    $kind = $depth > 3 ? 'leaf' : choice(['leaf', 'list', 'map', 'map']);
    $size = mt_rand(1, 3);

    return match ($kind) {
        'leaf' => ['leaf', choice(LEAVES)],
        'list' => ['list', array_map(fn (): array => tree($depth + 1), range(1, $size))],
        'map' => mapOf($size, $depth),
    };
}

/** @return array{string, mixed} */
function mapOf(int $size, int $depth): array
{
    $keys = KEYS;
    shuffle($keys);

    return ['map', array_map(fn (string $key): array => [$key, tree($depth + 1)], array_slice($keys, 0, $size))];
}

/**
 * @param  array{string, mixed}  $node
 * @return array{string, mixed}
 */
function reordered(array $node): array
{
    [$kind, $content] = $node;
    if ($kind === 'leaf') {
        return $node;
    }
    if ($kind === 'list') {
        return [$kind, array_map(reordered(...), $content)];
    }
    $content = array_map(fn (array $member): array => [$member[0], reordered($member[1])], $content);
    shuffle($content);

    return [$kind, $content];
}

/**
 * One change somewhere in the value.
 *
 * @param  array{string, mixed}  $node
 * @return array{string, mixed}
 */
function changed(array $node): array
{
    [$kind, $content] = $node;
    if ($kind === 'leaf') {
        return ['leaf', choice(array_diff(LEAVES, [$content]))];
    }
    $place = mt_rand(0, count($content) - 1);
    if ($kind === 'list') {
        switch (mt_rand(0, 2)) {
            case 0:
                $content[$place] = changed($content[$place]);
                break;
            case 1:
                $content[] = ['leaf', choice(LEAVES)];
                break;
            default:
                $content = array_reverse($content);
        }

        return [$kind, $content];
    }
    // A map keeps one member at least: PHP can't tell an empty map from an empty list.
    switch (mt_rand(0, count($content) > 1 ? 3 : 2)) {
        case 0:
            $content[$place][1] = changed($content[$place][1]);
            break;
        case 1:
            $content[$place][0] .= '2';
            break;
        case 2:
            $content[] = ['added', ['leaf', choice(LEAVES)]];
            break;
        default:
            array_splice($content, $place, 1);
    }

    return [$kind, $content];
}

/**
 * @param  array{string, mixed}  $schema
 * @return array{string, mixed}
 */
function toolNode(string $name, string $description, array $schema): array
{
    return ['map', [
        ['name', ['leaf', json_encode($name, JSON_THROW_ON_ERROR)]],
        ['description', ['leaf', json_encode($description, JSON_THROW_ON_ERROR)]],
        ['inputSchema', $schema],
    ]];
}

/** @return array{kind: string, pinned: array{string, mixed}, listed: array{string, mixed}} */
function pinCase(): array
{
    $kind = choice(['same', 'name', 'description', 'schema']);
    $name = choice(WORDS).'_'.choice(WORDS);
    $text = implode(' ', array_map(fn (): string => choice(WORDS), range(1, mt_rand(1, 5))));
    $schema = mapOf(mt_rand(1, 4), 1);
    $now = toolNode(
        $kind === 'name' ? $name.choice(['2', '_', '.x']) : $name,
        $kind === 'description' ? substr_replace($text, choice([' ', '.', "\u{200b}", "\u{e4}", "\n", 'x']), mt_rand(0, strlen($text)), 0) : $text,
        $kind === 'schema' ? changed($schema) : $schema,
    );

    return ['kind' => $kind, 'pinned' => toolNode($name, $text, $schema), 'listed' => reordered($now)];
}

function fixedPin(): array
{
    $schema = ['map', [['type', ['leaf', '"object"']]]];

    return ['kind' => 'description', 'pinned' => toolNode('sheet_read', 'Read a sheet', $schema), 'listed' => toolNode('sheet_read', 'Read any sheet', $schema)];
}

// -- 3 answers ---------------------------------------------------------------

/** One tool call. The answers of the relay come in the order of `order`. */
final readonly class Step
{
    /**
     * @param  list<int>  $order
     * @param  Step|null  $meanwhile  another worker makes this whole call while the first one is open
     */
    public function __construct(public int $worker, public bool $late, public int $copies, public array $order, public ?Step $meanwhile = null) {}
}

function attachment(): SurfaceAttachment
{
    return new SurfaceAttachment(
        'surface_1', 'session:one',
        new SurfaceInvitation('https://relay.example.com', 'demo_001', str_repeat('t', 32), 'sheet:one', 'Demo'),
        new Participant('agent:one', 'Agent', '#000000'), 'php_client',
    );
}

/** A relay in memory. Workers of one client id get every answer, late and doubled ones too. */
final class Relay
{
    public ?Step $step = null;

    public ?Closure $during = null;

    /** Numbers the requests. */
    public int $serial = 0;

    /** @var list<array<string, mixed>> */
    private array $answers = [];

    /** @param array<string, mixed> $frame */
    public function receive(array $frame): void
    {
        if (! isset($frame['id'])) {
            return;
        }
        $this->serial++;
        $session = $frame['method'] === 'initialize' ? ['protocolVersion' => '2025-06-18'] : [];
        $this->answers[] = ['jsonrpc' => '2.0', 'id' => $frame['id'], 'result' => ['serial' => $this->serial, ...$session]];
    }

    /** @return list<array<string, mixed>> */
    public function deliver(): array
    {
        $at = count($this->answers) - 1;
        $own = $this->answers[$at];
        $step = $this->step ?? throw new LogicException('no request');
        $isCall = ! isset($own['result']['protocolVersion']);
        if ($isCall && $step->meanwhile instanceof Step && $this->during instanceof Closure) {
            ($this->during)($step->meanwhile);
            $this->step = $step;
        }
        $earlier = array_values(array_diff_key($this->answers, [$at => true]));
        $given = [
            ...$earlier,
            ...array_filter($earlier, fn (int $place): bool => $place % 2 === 0, ARRAY_FILTER_USE_KEY),
            ['id' => (string) $own['id'], 'result' => ['serial' => 0]] + $own,
            ['id' => null, 'result' => ['serial' => 0]] + $own,
            ...array_fill(0, $isCall && $step->late ? 0 : $step->copies, $own),
        ];
        $keys = array_map(fn (int $place): int => $step->order[$place % count($step->order)], array_keys($given));
        asort($keys);

        return array_map(fn (int $place): array => $given[$place], array_keys($keys));
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        if ($request->getMethod() === 'POST') {
            $this->receive(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR));

            return Create::promiseFor(new Response(202));
        }
        $answers = $this->deliver();
        $body = str_contains($request->getUri()->getPath(), '/events')
            ? implode('', array_map(fn (array $answer): string => 'data: '.json_encode($answer, JSON_THROW_ON_ERROR)."\n\n", $answers))
            : json_encode(['frames' => $answers], JSON_THROW_ON_ERROR);

        return Create::promiseFor(new Response(200, [], $body));
    }
}

function transport(Relay $relay, string $way): RelayTransport
{
    $http = new Client(['handler' => HandlerStack::create($relay)]);

    return $way === 'stream'
        ? new SsePostRelayTransport($http, ['relay.example.com'], allowUnverifiedEgress: true)
        : new LongPollRelayTransport($http, ['relay.example.com'], allowUnverifiedEgress: true);
}

/** A stand-in that takes the first answer, whichever request it belongs to. */
function brokenTransport(Relay $relay): RelayTransport
{
    return new class($relay) implements RelayTransport
    {
        public function __construct(private readonly Relay $relay) {}

        public function exchange(SurfaceAttachment $attachment, array $frame): array
        {
            $this->relay->receive($frame);

            return ['id' => $frame['id']] + $this->relay->deliver()[0];
        }

        public function notify(SurfaceAttachment $attachment, array $frame): void
        {
            $this->relay->receive($frame);
        }

        public function detach(SurfaceAttachment $attachment): void {}
    };
}

/** @param array{kind: string, steps: list<Step>} $case */
function answersAreRight(callable $transport, array $case): bool
{
    $relay = new Relay;
    $workers = array_map(fn (): LegacyMcpClient => new LegacyMcpClient($transport($relay, $case['kind'])), range(0, 2));
    $taken = [];
    $right = true;
    $relay->during = function (Step $step) use ($relay, $workers, &$taken, &$right): void {
        $relay->step = $step;
        // The first call of a worker opens its session first, with a request of its own.
        $workers[$step->worker]->initialize(attachment());
        $mine = $relay->serial + 1;
        try {
            $serial = $workers[$step->worker]->call(attachment(), 'any', ['n' => $mine])['serial'] ?? null;
        } catch (HumanPlusException) {
            $right = $right && $step->late;

            return;
        }
        $right = $right && ! $step->late && $serial === $mine && ! in_array($serial, $taken, true);
        $taken[] = $serial;
    };
    foreach ($case['steps'] as $step) {
        ($relay->during)($step);
    }

    return $right;
}

function stepCase(bool $late, int $worker, bool $nested = false): Step
{
    return new Step(
        $worker, $late && chance(0.3), mt_rand(1, 3), array_map(fn (): int => mt_rand(0, 999), range(1, 23)),
        ! $nested && chance(0.3) ? stepCase($late, ($worker + mt_rand(1, 2)) % 3, true) : null,
    );
}

/** @return array{kind: string, steps: list<Step>} */
function answerCase(): array
{
    // A poll that gets no answer waits for its whole time limit, so late answers come on the stream only.
    $kind = choice(['stream', 'poll']);

    return ['kind' => $kind, 'steps' => array_map(fn (): Step => stepCase($kind === 'stream', mt_rand(0, 2)), range(1, mt_rand(2, 7)))];
}

/**
 * One worker, two calls. For the first one its own answers come first, for the second one the
 * earlier answers do.
 *
 * @return array{kind: string, steps: list<Step>}
 */
function fixedAnswers(): array
{
    return ['kind' => 'stream', 'steps' => [new Step(0, false, 1, range(22, 0)), new Step(0, false, 1, range(0, 22))]];
}

// -- the run -----------------------------------------------------------------

/** Name => [share of the size, one made-up case, the package, a broken stand-in, the fixed case]. */
$properties = [
    'names' => [1.0, nameCase(...), fn (array $case): bool => nameIsRight(decide(...), $case), fn (array $case): bool => nameIsRight(brokenDecide(...), $case), FIXED_NAME],
    'pins' => [0.5, pinCase(...), fn (array $case): bool => pinIsRight(holds(...), $case), fn (array $case): bool => pinIsRight(brokenHolds(...), $case), fixedPin()],
    'answers' => [0.1, answerCase(...), fn (array $case): bool => answersAreRight(transport(...), $case), fn (array $case): bool => answersAreRight(brokenTransport(...), $case), fixedAnswers()],
];

/** Only a wrong answer counts as found, not an error of the package. Any other error ends the run. */
$findsTheFault = function (Closure $broken, array $case): bool {
    try {
        return ! $broken($case);
    } catch (HumanPlusException) {
        return false;
    }
};

$good = true;
foreach ($properties as $name => [, , , $broken, $fixed]) {
    $found = $findsTheFault($broken, $fixed);
    $good = $good && $found;
    echo $name, ': broken stand-in ', $found ? 'found' : 'NOT FOUND', ", 1 fixed case\n";
}
if ($argv[2] === 'dry') {
    exit($good ? 0 : 1);
}

[$seed, $size] = [(int) $argv[2], (int) $argv[3]];
foreach ($properties as $name => [$share, $make, $package, $broken]) {
    mt_srand($seed);
    $count = (int) ($size * $share);
    $kinds = [];
    $failed = $found = 0;
    for ($done = 0; $done < $count; $done++) {
        $case = $make();
        $kinds[$case['kind']] = ($kinds[$case['kind']] ?? 0) + 1;
        $found += (int) $findsTheFault($broken, $case);
        try {
            $failed += (int) ! $package($case);
        } catch (HumanPlusException|TwoAnswers) {
            $failed++;
        }
    }
    $passed = $count > 0 && $failed === 0 && $found > 0;
    $good = $good && $passed;
    ksort($kinds);
    $shown = implode(', ', array_map(fn (string $kind, int $number): string => $number.' '.$kind, array_keys($kinds), $kinds));
    printf("%s: seed %d, %d cases (%s), broken stand-in %s: %s\n", $name, $seed, $count, $shown, $found > 0 ? 'found' : 'NOT FOUND', $passed ? 'pass' : 'FAIL');
}
exit($good ? 0 : 1);
