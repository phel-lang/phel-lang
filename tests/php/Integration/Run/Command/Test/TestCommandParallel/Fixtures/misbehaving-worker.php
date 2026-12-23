<?php

declare(strict_types=1);

// Stand-in for `bin/phel _test-worker` that answers every namespace with a
// pass, except:
// - `app.noisy-test` first writes far more to stderr than a pipe holds, with a
//   deadline, so a parent that never drains stderr gets a failure, not a hang;
// - `app.fatal-test` prints a fatal error to stdout and exits;
// - `app.stray-test` writes to stdout outside a frame and hangs;
// - `app.slow-start-test` needs 3 s until the library is loaded, says so, and
//   runs for 3 s.
// With PHEL_TEST_STARTED_LOG set, it appends every namespace it is given there.

$readExactly = static function (int $length): ?string {
    $data = '';
    while (\strlen($data) < $length) {
        $chunk = fread(STDIN, $length - \strlen($data));
        if ($chunk === false || $chunk === '') {
            return null;
        }

        $data .= $chunk;
    }

    return $data;
};

stream_set_blocking(STDERR, false);

while (($header = $readExactly(9)) !== null) {
    $request = json_decode((string) $readExactly((int) hexdec(substr($header, 0, 8))), true);
    $ok = true;

    $startedLog = (string) getenv('PHEL_TEST_STARTED_LOG');
    if ($startedLog !== '') {
        file_put_contents($startedLog, $request['ns'] . "\n", FILE_APPEND);
    }

    if ($request['ns'] === 'app.noisy-test') {
        $pending = str_repeat("deprecated: noise\n", 15_000);
        $deadline = microtime(true) + 60.0;
        while ($pending !== '' && microtime(true) < $deadline) {
            $written = fwrite(STDERR, $pending);
            $written > 0 ? $pending = substr($pending, $written) : usleep(1_000);
        }

        $ok = $pending === '';
    }

    if ($request['ns'] === 'app.fatal-test') {
        fwrite(STDOUT, "PHP Fatal error:  Allowed memory size exhausted in /app/fatal.phel\n");
        exit(255);
    }

    if ($request['ns'] === 'app.stray-test') {
        fwrite(STDOUT, "stray output that is not a frame\n");
        sleep(30);
    }

    if ($request['ns'] === 'app.slow-start-test') {
        sleep(3);
        $notice = json_encode(['type' => 'ready']);
        fwrite(STDOUT, str_pad(dechex(\strlen($notice)), 8, '0', STR_PAD_LEFT) . "\n" . $notice);
        sleep(3);
    }

    $body = json_encode([
        'index' => $request['index'],
        'ns' => $request['ns'],
        'ok' => $ok,
        'output' => $ok ? '' : 'stderr stayed full: the parent never drained it',
        'failed-tests' => [],
        'counts' => ['pass' => 1, 'total' => 1],
        'outcome' => 'verdict',
        'seconds' => 0.25,
    ]);
    fwrite(STDOUT, str_pad(dechex(\strlen($body)), 8, '0', STR_PAD_LEFT) . "\n" . $body);
}
