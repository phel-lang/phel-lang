<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

// A pre-commit hook exports these for the commit in progress. Tests that run
// git in a throwaway repo would inherit them and write into the committer's
// index, so the suite never sees them.
foreach (['GIT_DIR', 'GIT_INDEX_FILE', 'GIT_WORK_TREE'] as $gitVariable) {
    putenv($gitVariable);
    unset($_ENV[$gitVariable], $_SERVER[$gitVariable]);
}

(static function (): void {
    // Under paratest each worker is a separate process that re-runs this
    // bootstrap with a distinct TEST_TOKEN. Point the worker at its own system
    // temp dir so every sys_get_temp_dir()-derived path — the compiled-code
    // cache, the Gacela merged-config cache and the parallel-runner opcache
    // dir, both in-process and in spawned `bin/phel` subprocesses (which
    // inherit TMPDIR) — is worker-private and can never race a sibling worker.
    //
    // Read TMPDIR directly rather than sys_get_temp_dir(): the latter caches
    // its result for the lifetime of the process on the first call, so touching
    // it before the putenv() below would lock the cache to the shared base and
    // silently defeat the override.
    $token = getenv('TEST_TOKEN');
    if ($token === false || $token === '') {
        return;
    }

    $base = getenv('TMPDIR');
    if ($base === false || $base === '') {
        $base = DIRECTORY_SEPARATOR . 'tmp';
    }

    // TEST_TOKEN alone is not unique: paratest numbers workers 1, 2, 3 from
    // scratch in every run, so two checkouts of this repo running the suite at
    // once on one machine share a base TMPDIR, collide on the same worker
    // directory and delete each other's fixtures through the shutdown hook
    // below. The checkout hash keeps concurrent runs in separate namespaces.
    $checkout = substr(hash('xxh128', \dirname(__DIR__)), 0, 8);

    $workerTmp = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'phel-test-worker-' . $checkout . '-' . $token;
    if (!is_dir($workerTmp)) {
        @mkdir($workerTmp, 0o777, true);
    }

    putenv('TMPDIR=' . $workerTmp);
    $_ENV['TMPDIR'] = $workerTmp;
    $_SERVER['TMPDIR'] = $workerTmp;

    $configCache = $workerTmp . DIRECTORY_SEPARATOR . 'phel-phpunit-gacela-cache';
    putenv('GACELA_CACHE_DIR=' . $configCache);
    $_ENV['GACELA_CACHE_DIR'] = $configCache;
    $_SERVER['GACELA_CACHE_DIR'] = $configCache;

    $sharedCache = getenv('PHEL_TEST_SHARED_CACHE_DIR');
    if ($sharedCache === false || $sharedCache === '') {
        $sharedCache = $workerTmp . DIRECTORY_SEPARATOR . 'phel-cache';
    }

    putenv('PHEL_TEST_SHARED_CACHE_DIR=' . $sharedCache);
    putenv('PHEL_CACHE_DIR=' . $sharedCache);

    register_shutdown_function(static function () use ($workerTmp): void {
        // Queue cleanup after caches have run their deferred shutdown writes.
        register_shutdown_function(static function () use ($workerTmp): void {
            removeDirectory($workerTmp);
        });
    });
})();

(static function (): void {
    // A class's setUpBeforeClass, and every test in a child process, runs
    // before PerTestGacelaCacheExtension sets this, so Gacela would write its
    // cache under the project dir the test bootstraps, inside the repo.
    $cacheDir = getenv('GACELA_CACHE_DIR');
    if ($cacheDir !== false && $cacheDir !== '') {
        return;
    }

    // One per run: two runs at the same time delete each other's files.
    $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phel-phpunit-gacela-cache-' . getmypid();
    register_shutdown_function(static function () use ($cacheDir): void {
        removeDirectory($cacheDir);
    });
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0o777, true);
    }

    putenv('GACELA_CACHE_DIR=' . $cacheDir);
    $_ENV['GACELA_CACHE_DIR'] = $cacheDir;
    $_SERVER['GACELA_CACHE_DIR'] = $cacheDir;
})();

(static function (): void {
    // `phel eval` outside a project keeps its state in the user's cache
    // directory. Without this, every test that runs it writes to the real one.
    $userCache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phel-phpunit-user-cache-' . getmypid();
    @mkdir($userCache, 0o700, true);
    putenv('XDG_CACHE_HOME=' . $userCache);
    $_ENV['XDG_CACHE_HOME'] = $userCache;
    $_SERVER['XDG_CACHE_HOME'] = $userCache;

    register_shutdown_function(static function () use ($userCache): void {
        removeDirectory($userCache);
    });
})();

(static function (): void {
    $repoRoot = \dirname(__DIR__);

    // Build artefacts a previously killed integration test may have left
    // behind. While present, NamespaceFileGrouper sees a duplicate primary
    // definition for `phel.core`, `phel.string`, `phel.pprint`, ... in the
    // next run and writes a noisy warning to STDERR.
    $staleDirs = [
        $repoRoot . '/tests/php/Integration/Build/Command/out-load-e2e',
    ];

    foreach ($staleDirs as $dir) {
        if (is_dir($dir)) {
            removeDirectory($dir);
        }
    }
})();

function removeDirectory(string $target): void
{
    if (!is_dir($target)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $file) {
        $path = $file->getPathname();
        is_dir($path) ? @rmdir($path) : @unlink($path);
    }

    @rmdir($target);
}
