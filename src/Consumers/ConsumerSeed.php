<?php

declare(strict_types=1);

namespace ChangeCouncil\Consumers;

use ChangeCouncil\Models\Consumer;
use Illuminate\Container\Container;
use InvalidArgumentException;

/**
 * The members a host names for itself: `council.members`, then the rows of the
 * JSON file `council.members_file`. The package ships none. Seed data, NOT the
 * registry: a seeded member has no census, so a Change with no required voters
 * escalates until the census runs.
 *
 * A row is `{address, source?, packages?, watches?, silence_policy?,
 * internal?, notes?}`. Every row is checked before anything is written, and a
 * bad one throws, naming where it is.
 *
 * Re-seeding adds missing rows and missing packages; it never touches an
 * owner-set silence policy, a whitelist flag or a census, and it never touches
 * a member the owner removed (`Ledger::removeMember()`): a removed row stays
 * removed.
 */
final class ConsumerSeed
{
    private const KEYS = ['address', 'source', 'packages', 'watches', 'silence_policy', 'internal', 'notes'];

    /** Project-field limits lived under `council.members` in configs published earlier; they are not rows. */
    private const LEGACY_LIMITS = ['project_name_max' => true, 'project_description_max' => true];

    /** @return list<array{address: string, source: string, packages: list<array{ecosystem: string, name: string, constraint: string}>, watches: list<array{ecosystem: string, name: string}>, internal: bool, notes: string, silence_policy: string}> */
    public static function rows(): array
    {
        $app = Container::getInstance();
        $config = $app->make('config');

        $members = $config->get('council.members') ?? [];
        if (is_array($members)) {
            $members = array_diff_key($members, self::LEGACY_LIMITS);
        }
        if (! is_array($members) || ! array_is_list($members)) {
            throw new InvalidArgumentException('council.members must be a list of member rows.');
        }
        $rows = self::validated($members, 'council.members');

        $file = $config->get('council.members_file');
        if ($file === null || $file === '') {
            return $rows;
        }
        if (! is_string($file)) {
            throw new InvalidArgumentException('council.members_file must be a path to a JSON file.');
        }
        $path = preg_match('#^([A-Za-z]:)?[\\\\/]#', $file) === 1 ? $file : $app->basePath($file);
        $where = "council.members_file {$path}";
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("{$where} is missing or cannot be read.");
        }
        $json = (string) file_get_contents($path);
        // Decoded to objects first: an associative decode cannot tell {} from [].
        $top = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new InvalidArgumentException("{$where} is not valid JSON: ".json_last_error_msg().'.');
        }
        if (! is_array($top)) {
            throw new InvalidArgumentException("{$where} must hold a list of member rows.");
        }

        return [...$rows, ...self::validated((array) json_decode($json, true), $where)];
    }

    /**
     * @param list<mixed> $rows
     * @return list<array>
     */
    private static function validated(array $rows, string $where): array
    {
        $out = [];
        foreach ($rows as $index => $row) {
            $fail = fn (string $why) => new InvalidArgumentException("{$where} row {$index}: {$why}.");
            if (! is_array($row) || ($row !== [] && array_is_list($row))) {
                throw $fail('a member row must be an object');
            }
            $unknown = array_diff(array_keys($row), self::KEYS);
            if ($unknown !== []) {
                throw $fail('unknown key `'.implode('`, `', $unknown).'`');
            }
            $row += ['address' => null, 'source' => 'declared', 'packages' => [], 'watches' => [], 'internal' => false, 'notes' => '', 'silence_policy' => 'escalate'];

            if (! is_string($row['address']) || trim($row['address']) === '') {
                throw $fail('`address` must be a non-empty string');
            }
            if (! is_string($row['source']) || $row['source'] === '') {
                throw $fail('`source` must be a non-empty string');
            }
            if (! is_bool($row['internal'])) {
                throw $fail('`internal` must be true or false');
            }
            if (! is_string($row['notes'])) {
                throw $fail('`notes` must be a string');
            }
            if (! in_array($row['silence_policy'], Consumer::POLICIES, true)) {
                throw $fail('`silence_policy` must be one of '.implode(', ', Consumer::POLICIES));
            }
            foreach (['packages', 'watches'] as $key) {
                if (! is_array($row[$key]) || ! array_is_list($row[$key])) {
                    throw $fail("`{$key}` must be a list");
                }
                foreach ($row[$key] as $i => $package) {
                    if (! is_array($package) || ! self::filled($package['ecosystem'] ?? null) || ! self::filled($package['name'] ?? null)) {
                        throw $fail("`{$key}` entry {$i} needs a string `ecosystem` and `name`");
                    }
                    if ($key === 'packages') {
                        $package += ['constraint' => '*'];
                        if (! self::filled($package['constraint'])) {
                            throw $fail("`packages` entry {$i} has a `constraint` that is not a string");
                        }
                        $row[$key][$i] = $package;
                    }
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    private static function filled(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    /** @return array{created: int, updated: int} */
    public static function seed(): array
    {
        $created = 0;
        $updated = 0;
        foreach (self::rows() as $row) {
            $existing = Consumer::query()->where('address', $row['address'])->first();
            if ($existing === null) {
                Consumer::query()->create([
                    'address' => $row['address'],
                    'packages' => $row['packages'],
                    'watches' => $row['watches'],
                    'silence_policy' => $row['silence_policy'],
                    'whitelisted' => false,
                    'internal' => $row['internal'],
                    'source' => $row['source'],
                    'census_at' => null,
                    'notes' => $row['notes'],
                ]);
                $created++;

                continue;
            }
            if ($existing->getAttribute('removed_at') !== null) {
                // The owner removed it: re-seeding never brings a member back,
                // or changes what a former member declared.
                continue;
            }
            $packages = $existing->packages;
            $known = array_map(fn (array $p) => $p['ecosystem'].':'.$p['name'], $packages);
            foreach ($row['packages'] as $p) {
                if (! in_array($p['ecosystem'].':'.$p['name'], $known, true)) {
                    $packages[] = $p;
                    $known[] = $p['ecosystem'].':'.$p['name'];
                }
            }
            if ($packages !== $existing->packages) {
                $existing->forceFill(['packages' => $packages])->save();
                $updated++;
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }
}
