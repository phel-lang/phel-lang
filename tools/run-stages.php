<?php

declare(strict_types=1);

/**
 * Runs each Composer script named on the command line, in order, and keeps
 * going after one fails, so a single run of the gate reports every broken
 * stage. A Composer script list stops at its first failure, which left the
 * later stages unknown.
 *
 * Usage: php tools/run-stages.php <script>... [<option>...]
 *
 * Everything from the first argument that starts with `-` goes to every
 * stage, as Composer does for a script list: `composer test-compiler --
 * --filter=Foo` filters both suites.
 *
 * Exit code: 0 when every stage passed, 1 when any failed (whatever code the
 * stage itself returned, which the summary shows), 2 on a usage error.
 */

$stages = [];
$extraArgs = [];
foreach (\array_slice($argv, 1) as $argument) {
    if ($extraArgs !== [] || str_starts_with($argument, '-')) {
        $extraArgs[] = $argument;
    } else {
        $stages[] = $argument;
    }
}

if ($stages === []) {
    fwrite(STDERR, "Usage: php tools/run-stages.php <script>... [<option>...]\n");
    exit(2);
}

// Composer exports the path it was started from; fall back to the one on PATH.
$composerBinary = getenv('COMPOSER_BINARY');
$composer = \is_string($composerBinary) && $composerBinary !== ''
    ? escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($composerBinary)
    : 'composer';

// Each stage is its own Composer process with its own 300 s limit, which a
// suite outlasts on a slow machine. A limit the caller set is kept.
if (getenv('COMPOSER_PROCESS_TIMEOUT') === false) {
    putenv('COMPOSER_PROCESS_TIMEOUT=0');
}

$forwarded = $extraArgs === []
    ? ''
    : ' -- ' . implode(' ', array_map(escapeshellarg(...), $extraArgs));

/** @var list<array{string, int}> $results */
$results = [];
foreach ($stages as $stage) {
    echo "\n> stage: {$stage}\n";
    // The stage inherits this process's streams, so it keeps the terminal:
    // colours and progress bars survive.
    $process = proc_open(
        $composer . ' run-script ' . escapeshellarg($stage) . $forwarded,
        [STDIN, STDOUT, STDERR],
        $pipes,
    );
    $results[] = [$stage, \is_resource($process) ? proc_close($process) : 1];
}

$anyFailed = false;
echo "\nStages:\n";
foreach ($results as [$stage, $exitCode]) {
    if ($exitCode === 0) {
        echo "  passed  {$stage}\n";
    } else {
        $anyFailed = true;
        echo "  FAILED  {$stage} (exit {$exitCode})\n";
    }
}

exit($anyFailed ? 1 : 0);
