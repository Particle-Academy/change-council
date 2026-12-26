<?php

declare(strict_types=1);

use ChangeCouncil\Consumers\ConsumerSeed;
use ChangeCouncil\Models\Consumer;

/*
 * The package ships no members. A host names its own in `council.members`
 * and/or a JSON file (`council.members_file`).
 */

/** Write a seed file under the app's base path; returns its name relative to it. */
function seedFile(string $contents): string
{
    $name = 'members-'.bin2hex(random_bytes(6)).'.json';
    file_put_contents(app()->basePath($name), $contents);

    return $name;
}

test('with nothing configured there are no rows, and the command says so and exits 0', function (): void {
    councilApp();

    [$code, $output] = runCommandWithCode('council:seed-consumers');

    expect(ConsumerSeed::rows())->toBe([])
        ->and($code)->toBe(0)
        ->and($output)->toContain('nothing')
        ->and($output)->toContain('council.members')
        ->and($output)->toContain('council.members_file')
        ->and($output)->toContain('COUNCIL_MEMBERS_FILE')
        ->and(Consumer::query()->count())->toBe(0);
});

test('config rows are seeded, with defaults filled', function (): void {
    councilApp(['council.members' => [['address' => 'app-one@example-one']]]);

    expect(ConsumerSeed::rows())->toBe([[
        'address' => 'app-one@example-one', 'source' => 'declared', 'packages' => [], 'watches' => [],
        'internal' => false, 'notes' => '', 'silence_policy' => 'escalate',
    ]]);

    runCommand('council:seed-consumers');
    $member = Consumer::query()->sole();

    expect($member->address)->toBe('app-one@example-one')
        ->and($member->source)->toBe('declared')
        ->and($member->silence_policy)->toBe('escalate')
        ->and($member->whitelisted)->toBeFalse()
        ->and($member->census_at)->toBeNull();
});

test('a row keeps what it declares; a package without a constraint means any', function (): void {
    councilApp(['council.members' => [[
        'address' => 'app-one@example-one', 'source' => 'inferred', 'internal' => true, 'notes' => 'App One.',
        'silence_policy' => 'proceed_and_notify',
        'packages' => [['ecosystem' => 'npm', 'name' => '@example/one']],
        'watches' => [['ecosystem' => 'composer', 'name' => 'example/two']],
    ]]]);

    runCommand('council:seed-consumers');
    $member = Consumer::query()->sole();

    expect($member->source)->toBe('inferred')
        ->and($member->internal)->toBeTrue()
        ->and($member->notes)->toBe('App One.')
        ->and($member->silence_policy)->toBe('proceed_and_notify')
        ->and($member->packages)->toBe([['ecosystem' => 'npm', 'name' => '@example/one', 'constraint' => '*']])
        ->and($member->watches)->toBe([['ecosystem' => 'composer', 'name' => 'example/two']]);
});

test('file rows are read from a path relative to the base path, or an absolute one', function (bool $absolute): void {
    councilApp();
    $name = seedFile('[{"address": "app-two@example-two"}]');
    app('config')->set('council.members_file', $absolute ? app()->basePath($name) : $name);

    try {
        expect(array_column(ConsumerSeed::rows(), 'address'))->toBe(['app-two@example-two']);
    } finally {
        unlink(app()->basePath($name));
    }
})->with(['relative' => [false], 'absolute' => [true]]);

test('config and file rows merge, file rows last; a repeated address only adds packages', function (): void {
    $row = fn (string $name, string $notes) => ['address' => 'app-one@example-one', 'notes' => $notes, 'packages' => [['ecosystem' => 'npm', 'name' => $name]]];
    councilApp(['council.members' => [$row('@example/one', 'from config'), ['address' => 'app-two@example-two']]]);
    $name = seedFile(json_encode([$row('@example/two', 'from file'), ['address' => 'app-three@example-three']]));
    app('config')->set('council.members_file', $name);

    try {
        expect(array_column(ConsumerSeed::rows(), 'address'))->toBe(['app-one@example-one', 'app-two@example-two', 'app-one@example-one', 'app-three@example-three']);
        runCommand('council:seed-consumers');
        $member = Consumer::query()->where('address', 'app-one@example-one')->sole();

        expect(Consumer::query()->count())->toBe(3)
            ->and($member->notes)->toBe('from config')
            ->and(array_column($member->packages, 'name'))->toBe(['@example/one', '@example/two']);
    } finally {
        unlink(app()->basePath($name));
    }
});

test('an invalid row throws, naming where and which, and nothing is seeded', function (mixed $bad, string $problem): void {
    councilApp(['council.members' => [['address' => 'app-one@example-one'], $bad]]);

    expect(fn () => ConsumerSeed::seed())->toThrow(InvalidArgumentException::class, 'council.members row 1')
        ->and(fn () => ConsumerSeed::seed())->toThrow(InvalidArgumentException::class, $problem)
        ->and(Consumer::query()->count())->toBe(0);
})->with([
    'not an object' => ['app-two@example-two', 'must be an object'],
    'no address' => [['notes' => 'x'], '`address`'],
    'address not a string' => [['address' => 7], '`address`'],
    'blank address' => [['address' => ' '], '`address`'],
    'unknown key' => [['address' => 'a@example', 'silence-policy' => 'escalate'], 'silence-policy'],
    'packages not a list' => [['address' => 'a@example', 'packages' => 'example/one'], '`packages`'],
    'package without a name' => [['address' => 'a@example', 'packages' => [['ecosystem' => 'npm']]], '`packages`'],
    'package without an ecosystem' => [['address' => 'a@example', 'packages' => [['name' => 'x']]], '`packages`'],
    'constraint not a string' => [['address' => 'a@example', 'packages' => [['ecosystem' => 'npm', 'name' => 'x', 'constraint' => 1]]], '`packages`'],
    'watches not a list' => [['address' => 'a@example', 'watches' => ['ecosystem' => 'npm', 'name' => 'x']], '`watches`'],
    'watch not an object' => [['address' => 'a@example', 'watches' => ['x']], '`watches`'],
    'unknown silence policy' => [['address' => 'a@example', 'silence_policy' => 'ignore'], '`silence_policy`'],
    'internal not a bool' => [['address' => 'a@example', 'internal' => 'yes'], '`internal`'],
    'notes not a string' => [['address' => 'a@example', 'notes' => ['x']], '`notes`'],
    'source not a string' => [['address' => 'a@example', 'source' => ''], '`source`'],
]);

test('a bad row in the file names the file and the row', function (): void {
    councilApp();
    $name = seedFile('[{"address": "app-one@example-one"}, {"notes": "no address"}]');
    app('config')->set('council.members_file', $name);

    try {
        expect(fn () => ConsumerSeed::seed())->toThrow(InvalidArgumentException::class, $name.' row 1')
            ->and(Consumer::query()->count())->toBe(0);
    } finally {
        unlink(app()->basePath($name));
    }
});

test('a missing file throws, naming it, even when config has rows', function (): void {
    councilApp(['council.members' => [['address' => 'app-one@example-one']], 'council.members_file' => 'no-such-members.json']);

    expect(fn () => runCommand('council:seed-consumers'))->toThrow(InvalidArgumentException::class, 'no-such-members.json')
        ->and(Consumer::query()->count())->toBe(0);
});

test('a directory is not a readable file', function (): void {
    councilApp();
    app('config')->set('council.members_file', sys_get_temp_dir());

    expect(fn () => ConsumerSeed::rows())->toThrow(InvalidArgumentException::class, sys_get_temp_dir());
});

test('a file that is not a JSON list throws, naming it', function (string $contents, string $problem): void {
    councilApp();
    $name = seedFile($contents);
    app('config')->set('council.members_file', $name);

    try {
        expect(fn () => ConsumerSeed::rows())->toThrow(InvalidArgumentException::class, $name)
            ->and(fn () => ConsumerSeed::rows())->toThrow(InvalidArgumentException::class, $problem);
    } finally {
        unlink(app()->basePath($name));
    }
})->with([
    'not json' => ['[{"address": ', 'not valid JSON'],
    'empty' => ['', 'not valid JSON'],
    'an object' => ['{"address": "app-one@example-one"}', 'must hold a list'],
    'an empty object' => ['{}', 'must hold a list'],
    'a string' => ['"app-one@example-one"', 'must hold a list'],
]);

test('council.members that is not a list throws', function (mixed $members): void {
    councilApp(['council.members' => $members]);

    expect(fn () => ConsumerSeed::rows())->toThrow(InvalidArgumentException::class, 'council.members');
})->with(['a string' => ['app-one@example-one'], 'keyed' => [['one' => ['address' => 'app-one@example-one']]]]);

test('a config published before members became rows keeps its project limits and seeds nothing', function (): void {
    councilApp(['council.members' => ['project_name_max' => 3, 'project_description_max' => 9]]);
    consumer('app-one@example-one', ['example/one']);

    expect(ConsumerSeed::rows())->toBe([])
        ->and(fn () => ledger()->setProject('app-one@example-one', ['project_name' => 'long name'], 'owner@example.com'))->toThrow(\ChangeCouncil\Ledger\Refused::class);
});

test('member_limits sets the project field limits', function (): void {
    councilApp(['council.member_limits' => ['project_name_max' => 3, 'project_description_max' => 9]]);
    consumer('app-one@example-one', ['example/one']);

    expect(fn () => ledger()->setProject('app-one@example-one', ['project_name' => 'long name'], 'owner@example.com'))->toThrow(\ChangeCouncil\Ledger\Refused::class);
});

test('the shipped config names no member, no whitelisted agent or author, and no host', function (): void {
    foreach (['COUNCIL_MEMBERS_FILE', 'COUNCIL_WHITELIST_AGENTS', 'COUNCIL_GITHUB_AUTHORS', 'COUNCIL_LAB_URL', 'APP_URL'] as $name) {
        expect(getenv($name))->toBeFalse();
    }
    councilApp();
    $config = require dirname(__DIR__, 2).'/config/council.php';

    expect($config['members'])->toBe([])
        ->and($config['members_file'])->toBeNull()
        ->and($config['whitelist']['agents'])->toBe([])
        ->and($config['whitelist']['github_authors'])->toBe([])
        ->and($config['lab_url'])->toBe('http://localhost/council');
});
