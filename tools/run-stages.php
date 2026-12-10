<?php

declare(strict_types=1);

/**
 * Runs each Composer script named on the command line, in order, and keeps
 * going after one fails, so a single run of the gate reports every broken
 * stage. A Composer script list stops at its first failure, which left the
 * later stages unknown.
 *
 * Usage: php tools/run-stages.php <script>...
 *
 * Exit code: 0 when every stage passed, 1 when any failed (whatever code the
 * stage itself returned, which the summary shows), 2 on a usage error.
 */

$stages = \array_slice($argv, 1);
if ($stages === []) {
    fwrite(STDERR, "Usage: php tools/run-stages.php <script>...\n");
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

/** @var array<string, int> $results */
$results = [];
foreach ($stages as $stage) {
    echo "\n> stage: {$stage}\n";
    $exitCode = 0;
    passthru($composer . ' run-script ' . escapeshellarg($stage), $exitCode);
    $results[$stage] = $exitCode;
}

$failed = array_filter($results, static fn(int $exitCode): bool => $exitCode !== 0);

echo "\nStages:\n";
foreach ($results as $stage => $exitCode) {
    echo $exitCode === 0
        ? "  passed  {$stage}\n"
        : "  FAILED  {$stage} (exit {$exitCode})\n";
}

exit($failed === [] ? 0 : 1);
