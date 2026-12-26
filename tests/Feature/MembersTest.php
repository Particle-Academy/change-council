<?php

declare(strict_types=1);

use ChangeCouncil\Ledger\Refused;
use ChangeCouncil\Members\Members;
use ChangeCouncil\Models\AuditEvent;
use ChangeCouncil\Models\Consumer;
use Illuminate\Support\Carbon;

/*
 * Council members are the consumer rows. The owner asked for a members list, a
 * profile per member with its project and voting record, and a vote weight per
 * member. Weight and project fields are owner-set through the ledger and
 * audited, like the silence policy.
 */

beforeEach(function (): void {
    councilApp();
    consumer('app-one@example-one', ['particle-academy/prism', 'particle-academy/prism-harness'], extra: ['watches' => [['ecosystem' => 'npm', 'name' => '@particle-academy/react-fancy']]]);
    consumer('app-two@example-four', ['particle-academy/prism']);
    consumer('app-dev@example-internal', ['particle-academy/prism'], extra: ['internal' => true]);
});

function members(): Members
{
    return app(Members::class);
}

test('setWeight stores a non-negative integer, audits from and to, and refuses anything else', function (): void {
    $updated = ledger()->setWeight('app-one@example-one', 3, 'owner@example.com');
    $event = AuditEvent::query()->where('type', 'consumer.weight')->first();

    expect($updated->weight)->toBe(3)
        ->and(Consumer::query()->where('address', 'app-one@example-one')->value('weight'))->toBe(3)
        ->and($event->actor)->toBe('owner:owner@example.com')
        ->and($event->change_id)->toBeNull()
        ->and($event->data)->toBe(['address' => 'app-one@example-one', 'from' => 1, 'to' => 3])
        ->and(ledger()->setWeight('app-one@example-one', 0, 'owner@example.com')->weight)->toBe(0);

    foreach ([-1, 1.5, '2', null, true, 1001] as $bad) {
        expect(fn () => ledger()->setWeight('app-one@example-one', $bad, 'owner@example.com'))->toThrow(Refused::class, 'invalid_weight');
    }
    expect(fn () => ledger()->setWeight('nobody@nowhere', 1, 'owner@example.com'))->toThrow(Refused::class, 'not_found')
        ->and(AuditEvent::query()->where('type', 'consumer.weight')->count())->toBe(2);
});

test('the weight ceiling is a setting', function (): void {
    app('config')->set('council.weights.max', 5);

    expect(fn () => ledger()->setWeight('app-one@example-one', 6, 'owner@example.com'))->toThrow(Refused::class, 'invalid_weight')
        ->and(ledger()->setWeight('app-one@example-one', 5, 'owner@example.com')->weight)->toBe(5);
});

test('project fields are owner-set, trimmed, audited by field name only, and the URL must be http or https', function (): void {
    $updated = ledger()->setProject('app-one@example-one', [
        'project_name' => '  App One  ',
        'project_description' => 'Moves money.',
        'project_url' => 'https://app-one.example.com/repo',
    ], 'owner@example.com');
    $event = AuditEvent::query()->where('type', 'consumer.project')->first();

    expect($updated->only(['project_name', 'project_description', 'project_url']))->toBe(['project_name' => 'App One', 'project_description' => 'Moves money.', 'project_url' => 'https://app-one.example.com/repo'])
        ->and($event->data)->toBe(['address' => 'app-one@example-one', 'fields' => ['project_name', 'project_description', 'project_url']])
        ->and(ledger()->setProject('app-one@example-one', ['project_url' => 'http://app-one.example.com'], 'o')->project_url)->toBe('http://app-one.example.com')
        ->and(ledger()->setProject('app-one@example-one', ['project_url' => null, 'project_name' => ''], 'o')->only(['project_name', 'project_url']))->toBe(['project_name' => null, 'project_url' => null]);

    foreach (['javascript:alert(1)', 'data:text/html,x', 'ftp://example.com', '//example.com', 'https://', 'not a url', 'HTTPS://ok.example.com x', str_repeat('a', 10)] as $bad) {
        expect(fn () => ledger()->setProject('app-one@example-one', ['project_url' => $bad], 'o'))->toThrow(Refused::class, 'invalid_url');
    }
    expect(fn () => ledger()->setProject('app-one@example-one', ['project_name' => str_repeat('x', 201)], 'o'))->toThrow(Refused::class, 'too_long')
        ->and(fn () => ledger()->setProject('app-one@example-one', ['project_description' => str_repeat('x', 5001)], 'o'))->toThrow(Refused::class, 'too_long')
        ->and(fn () => ledger()->setProject('app-one@example-one', ['owner' => 'me'], 'o'))->toThrow(Refused::class, 'invalid_request')
        ->and(fn () => ledger()->setProject('app-one@example-one', ['project_name' => 7], 'o'))->toThrow(Refused::class, 'invalid_request')
        ->and(Consumer::query()->where('address', 'app-one@example-one')->value('project_url'))->toBeNull();
});

test('the list counts each member\'s votes, verdicts, missed petitions and last vote, from the real ledger', function (): void {
    // Change 1: app-one blocks in round 1, approves round 2; app-two approves both.
    $one = propose();
    vote($one, 'app-one@example-one', 'conflict');
    vote($one, 'app-two@example-four');
    ledger()->tally();
    Carbon::setTestNow('2026-10-28 09:00:00');
    $one = ledger()->revise($one->fresh(), "Revised.\n", 'maintainer@example-home');
    vote($one, 'app-one@example-one');
    vote($one, 'app-two@example-four', 'abstain');
    ledger()->tally();

    // Change 2: app-one stays silent past the deadline and its extension.
    Carbon::setTestNow('2026-10-29 10:00:00');
    $two = propose(['title' => 'second']);
    vote($two, 'app-two@example-four');
    pastDeadline($two);
    ledger()->tally();
    pastDeadline($two);
    ledger()->tally();

    $rows = collect(members()->list())->keyBy('address');
    $appOne = $rows['app-one@example-one'];

    expect($rows->keys()->all())->toBe(['app-dev@example-internal', 'app-one@example-one', 'app-two@example-four'])
        ->and($appOne['name'])->toBe('app-one')
        ->and($appOne['weight'])->toBe(1)
        ->and($appOne['package_count'])->toBe(2)
        ->and($appOne['stats'])->toBe([
            'petitions' => 3, 'cast' => 2, 'approve' => 1, 'conflict' => 1, 'abstain' => 0,
            'missed' => 1, 'pending' => 0, 'withdrawn' => 0, 'last_vote_at' => '2026-10-28T09:00:00Z',
        ])
        ->and($rows['app-two@example-four']['stats'])->toMatchArray(['petitions' => 3, 'cast' => 3, 'approve' => 2, 'abstain' => 1, 'missed' => 0, 'last_vote_at' => '2026-10-29T10:00:00Z'])
        ->and($rows['app-dev@example-internal']['stats'])->toMatchArray(['petitions' => 0, 'cast' => 0, 'last_vote_at' => null])
        ->and($rows['app-dev@example-internal']['internal'])->toBeTrue();
});

test('the voting record lists every petition newest first, across rounds, with verdict, impact, severity, timestamps and lateness', function (): void {
    $one = propose();
    ledger()->markSent(petitionFor($one, 'app-one@example-one'), '{"ok":true,"delivered":1}');
    Carbon::setTestNow('2026-10-27 13:00:00');
    vote($one, 'app-one@example-one', 'conflict', ['reason' => 'Breaks approvals.']);
    vote($one, 'app-two@example-four');
    ledger()->tally();
    Carbon::setTestNow('2026-10-28 09:00:00');
    $one = ledger()->revise($one->fresh(), "Revised.\n", 'maintainer@example-home');
    vote($one, 'app-one@example-one');
    vote($one, 'app-two@example-four');
    ledger()->tally();

    // A second Change: app-one on catch-up answers late.
    ledger()->setSilencePolicy('app-one@example-one', 'proceed_and_notify', 'owner@example.com');
    Carbon::setTestNow('2026-10-29 10:00:00');
    $two = propose(['title' => 'second']);
    vote($two, 'app-two@example-four');
    pastDeadline($two);
    ledger()->tally();
    pastDeadline($two);
    ledger()->tally();
    vote($two, 'app-one@example-one');

    // A third: app-one undelivered, still open.
    Carbon::setTestNow('2026-10-30 10:00:00');
    $three = propose(['title' => 'third']);
    ledger()->markSent(petitionFor($three, 'app-one@example-one'), '{"result":{"isError":true,"content":[{"type":"text","text":"No agent matches"}]}}');

    $record = members()->record(Consumer::query()->where('address', 'app-one@example-one')->first());

    expect(array_map(fn ($r) => [$r['change']['ref'], $r['round'], $r['verdict']], $record))->toBe([
        ['CC-fancy-0003', 1, 'undelivered'],
        ['CC-fancy-0002', 1, 'approve'],
        ['CC-fancy-0001', 2, 'approve'],
        ['CC-fancy-0001', 1, 'conflict'],
    ])
        ->and($record[1]['late'])->toBeTrue()
        ->and($record[1]['outcome'])->toBe('silent')
        ->and($record[2]['late'])->toBeFalse()
        ->and($record[3]['change']['title'])->toBe('prism 0.140: approvals fail closed')
        ->and($record[3]['reason'])->toBe('Breaks approvals.')
        ->and($record[3]['impact'][0]['severity'])->toBe('blocker')
        ->and($record[3]['severity'])->toBe('blocker')
        ->and($record[3]['sent_at'])->toBe('2026-10-27T12:00:00Z')
        ->and($record[3]['replied_at'])->toBe('2026-10-27T13:00:00Z')
        ->and($record[0]['replied_at'])->toBeNull()
        ->and($record[0]['severity'])->toBeNull();
});

test('the 0.5 migration keeps every existing row and gives each member weight 1', function (): void {
    $files = glob(dirname(__DIR__, 2).'/database/migrations/*members*.php') ?: [];
    expect($files)->toHaveCount(1);
    $migration = require $files[0];
    $migration->down();
    expect(\Illuminate\Support\Facades\Schema::hasColumn('council_consumers', 'weight'))->toBeFalse();
    $before = Consumer::query()->orderBy('address')->pluck('address')->all();

    $migration->up();

    expect(Consumer::query()->orderBy('address')->pluck('address')->all())->toBe($before)
        ->and(Consumer::query()->pluck('weight')->unique()->values()->all())->toBe([1])
        ->and(\Illuminate\Support\Facades\Schema::hasColumns('council_consumers', ['project_name', 'project_description', 'project_url']))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('council_changes', 'blocking_below_threshold'))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Schema::hasTable('council_settings'))->toBeTrue();
});

/*
 * A host's own migration that seeds consumers can run BEFORE the 0.5 migration
 * (one host seeds at 2026_10_29). The model must not name a column that does not
 * exist yet on insert, or every fresh install of that host fails to migrate.
 */
test('a consumer can be created before the 0.5 migration has run', function (): void {
    $files = glob(dirname(__DIR__, 2).'/database/migrations/*members*.php') ?: [];
    (require $files[0])->down();

    $seeded = consumer('early@seed', ['particle-academy/prism']);

    expect($seeded->exists)->toBeTrue()
        ->and(Consumer::query()->where('address', 'early@seed')->exists())->toBeTrue();
});

test('a project URL that reached the row some other way is never handed out unless it is http or https', function (): void {
    Consumer::query()->where('address', 'app-one@example-one')->update(['project_url' => 'javascript:alert(1)']);

    expect(members()->profile(Consumer::query()->where('address', 'app-one@example-one')->first())['project_url'])->toBeNull();
});
