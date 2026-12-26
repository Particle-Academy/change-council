<?php

declare(strict_types=1);

/*
 * The package names nobody's agents. Every `name@workspace` address in what it
 * ships or documents must be a neutral example: a workspace starting with
 * `example`, or the literal placeholder `name@workspace`.
 */

test('shipped code and docs hold only neutral example agent addresses', function (): void {
    $root = dirname(__DIR__, 2);
    $files = [$root.'/README.md', $root.'/AGENTS.md'];
    foreach (['src', 'config', 'docs', 'resources', 'database'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = $file->getPathname();
        }
    }

    // Not an email (no dot-suffix) and not a version ref (`checkout@v7`, `prism@0`).
    $address = '/(?<![A-Za-z0-9_.@\/-])[A-Za-z][A-Za-z0-9_-]*@(?!v\d)[A-Za-z][A-Za-z0-9_-]*+(?!\.[A-Za-z0-9])/';
    $neutral = '/@example(-[a-z0-9]+)*$|^name@(workspace|version)$|@my-workspace$/D';

    $found = [];
    foreach ($files as $file) {
        preg_match_all($address, (string) file_get_contents($file), $matches);
        foreach ($matches[0] as $match) {
            if (preg_match($neutral, $match) !== 1) {
                $found[] = substr($file, strlen($root) + 1).': '.$match;
            }
        }
    }

    expect(count($files))->toBeGreaterThan(50)
        ->and(array_values(array_unique($found)))->toBe([]);
});
