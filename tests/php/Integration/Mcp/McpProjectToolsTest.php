<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mcp;

use PhelTest\Support\Subprocess;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function basename;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function sprintf;
use function str_ends_with;
use function substr;
use function sys_get_temp_dir;
use function trim;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * `phel mcp` tools against a fixture project: tests, lint, doc, navigation,
 * hostile project code and `--project-dir`.
 */
final class McpProjectToolsTest extends AbstractMcpCommandTestCase
{
    public function test_project_tools_in_a_project_that_prints_while_it_loads(): void
    {
        $project = $this->project();
        $run = $this->mcp([
            $this->call(1, 'test', ['paths' => ['tests/app/calc_test.phel']]),
            $this->call(2, 'test', ['paths' => ['tests/app/failing_test.phel']]),
            $this->call(3, 'lint', ['paths' => ['src']]),
            $this->call(4, 'doc', ['search' => 'reduce-kv']),
            $this->call(5, 'resolve', ['namespace' => 'app.main', 'symbol' => 'app.calc/add']),
            $this->call(6, 'references', ['namespace' => 'app.calc', 'symbol' => 'add']),
            $this->call(7, 'complete', ['source' => "(ns app.main)\n(reduce-", 'line' => 2, 'col' => 9]),
            $this->call(8, 'analyze', ['path' => 'src/app/main.phel']),
            $this->call(9, 'doc', ['search' => 'app.calc/add']),
        ], $project, 9);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        [$passing, $failing, $lint, $doc, $resolve, $references, $complete, $analyze, $projectDoc] = array_column($run['lines'], 'result');

        self::assertFalse($passing['isError'], json_encode($passing, JSON_THROW_ON_ERROR));
        self::assertSame(['tests' => 1, 'failures' => 0, 'errors' => 0, 'skipped' => 0], $passing['structuredContent']['counts']);
        self::assertTrue($failing['isError']);
        self::assertSame('wrong sum; Form: (= 4 (+ 1 2)); expected: 4; actual: 3', $failing['structuredContent']['failed'][0]['message']);
        self::assertSame([], $lint['structuredContent']['diagnostics']);
        self::assertSame('core/reduce-kv', $doc['structuredContent']['matches'][0]['name']);
        self::assertSame('add', $resolve['structuredContent']['definition']['name']);
        self::assertStringEndsWith('calc.phel', $resolve['structuredContent']['definition']['uri']);
        $referenceUris = array_column($references['structuredContent']['references'], 'uri');
        self::assertNotEmpty(array_filter($referenceUris, static fn(string $uri): bool => str_ends_with($uri, 'main.phel')), 'the calc/add use through its alias');
        self::assertContains('reduce-kv', array_column($complete['structuredContent']['completions'], 'label'));
        self::assertSame([], $analyze['structuredContent']['diagnostics']);
        self::assertSame('app.calc/add', $projectDoc['structuredContent']['matches'][0]['name'], 'doc loads the project in its child');
    }

    public function test_project_code_that_writes_stdout_and_exits_cannot_take_the_server_down(): void
    {
        $project = $this->project();
        file_put_contents(
            $project . '/src/app/hostile.phel',
            "(ns app.hostile)\n(php/fwrite php/STDOUT \"raw stdout\\n\")\n(defn helper [x] x)\n(php/exit 7)\n",
        );
        file_put_contents($project . '/src/app/uses_hostile.phel', "(ns app.uses-hostile\n  (:require app.hostile :as h))\n(defn f [x] (h/helper x))\n");

        $run = $this->mcp([
            $this->call(1, 'analyze', ['path' => 'src/app/uses_hostile.phel']),
            $this->call(2, 'references', ['namespace' => 'app.hostile', 'symbol' => 'helper']),
            $this->request(3, 'tools/list'),
        ], $project, 3);

        // mcp() already checked that every stdout line is a JSON-RPC message.
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame([1, 2, 3], array_column($run['lines'], 'id'));
        $analyze = $run['lines'][0]['result'];
        self::assertTrue($analyze['isError']);
        self::assertSame(7, $analyze['structuredContent']['exitCode']);
        self::assertStringContainsString('raw stdout', (string) $analyze['structuredContent']['output']);
        self::assertSame([[3, 16, 3, 22]], array_map(
            static fn(array $r): array => [$r['line'], $r['col'], $r['endLine'], $r['endCol']],
            array_values(array_filter($run['lines'][1]['result']['structuredContent']['references'], static fn(array $r): bool => str_ends_with($r['uri'], 'uses_hostile.phel'))),
        ), 'the use through the h alias, spanning helper');
    }

    public function test_what_agents_need_from_a_project(): void
    {
        $project = $this->project();
        file_put_contents($project . '/src/app/user_repository.phel', "(ns app.user-repository)\n\n(defn find-user\n  \"Finds a user.\"\n  [id]\n  id)\n");
        file_put_contents($project . '/src/app/uses_refer.phel', "(ns app.uses-refer\n  (:require app.calc :refer [add]))\n\n(defn twice [x]\n  (add x x))\n");
        file_put_contents($project . '/src/app/uses_repo.phel', "(ns app.uses-repo\n  (:require app.user-repository :as repo))\n\n(defn load [id]\n  (repo/find-user id))\n");
        file_put_contents($project . '/tests/app/plain_failing_test.phel', "(ns app.plain-failing-test\n  (:require phel.test :refer [deftest is]))\n\n(deftest sums\n  (is (= 4 (+ 1 2))))\n");

        $run = $this->mcp([
            $this->call(1, 'test', ['paths' => ['tests']]),
            $this->call(2, 'doc', ['search' => 'add']),
            $this->call(3, 'doc', ['search' => 'find-user']),
            $this->call(4, 'doc', ['search' => 'join', 'namespaces' => ['string']]),
            $this->call(5, 'references', ['namespace' => 'app.uses-refer', 'symbol' => 'add']),
            $this->call(6, 'eval', ['code' => '(map (fn [y] (throw (new \Exception "lazy"))) [1 2])', 'timeoutSeconds' => self::COLD_PROJECT_TIMEOUT]),
            $this->call(7, 'eval', ['code' => '(php/fwrite php/STDERR "to stderr") 1']),
            $this->call(8, 'eval', ['code' => '(php/str_repeat "x" 2000000000)']),
            $this->call(9, 'resolve', ['namespace' => 'app.uses-repo', 'symbol' => 'repo/find-user']),
            $this->call(10, 'references', ['namespace' => 'app.uses-repo', 'symbol' => 'repo/find-user']),
        ], $project);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        [$tests, $docAdd, $docHyphen, $docShort, $references, $lazy, $stderr, $memory, $aliasResolve, $aliasReferences] = array_column($run['lines'], 'result');

        // A directory runs every test file under it.
        self::assertSame(3, $tests['structuredContent']['counts']['tests'], json_encode($tests, JSON_THROW_ON_ERROR));
        $messages = array_column($tests['structuredContent']['failed'], 'message');
        self::assertContains('wrong sum; Form: (= 4 (+ 1 2)); expected: 4; actual: 3', $messages);
        self::assertContains('Form: (= 4 (+ 1 2)); expected: 4; actual: 3', $messages, 'a failure without a message still says why');

        $addMatch = array_values(array_filter($docAdd['structuredContent']['matches'], static fn(array $m): bool => $m['name'] === 'app.calc/add'));
        self::assertCount(1, $addMatch, 'the bare name finds the project function');
        self::assertArrayNotHasKey('description', $addMatch[0]);
        self::assertArrayNotHasKey('githubUrl', $addMatch[0], 'project code is not in the phel-lang repository');
        self::assertArrayHasKey('matchesOmitted', $docAdd['structuredContent']);

        $hyphen = $docHyphen['structuredContent']['matches'][0];
        self::assertSame('app.user-repository/find-user', $hyphen['name']);
        self::assertSame('(:require app.user-repository :refer [find-user])', $hyphen['require']);

        self::assertSame('string/join', $docShort['structuredContent']['matches'][0]['name']);

        $referUris = array_column($references['structuredContent']['references'], 'uri');
        self::assertCount(2, array_filter($referUris, static fn(string $uri): bool => str_ends_with($uri, 'uses_refer.phel')), 'the :refer entry and the use');

        self::assertTrue($lazy['isError']);
        self::assertSame(['lazy', 'Exception', 'print'], [$lazy['structuredContent']['error'], $lazy['structuredContent']['exceptionClass'], $lazy['structuredContent']['phase']]);

        self::assertSame('to stderr', $stderr['structuredContent']['stderr']);

        self::assertTrue($memory['isError']);
        self::assertStringContainsString('Allowed memory size', (string) $memory['structuredContent']['log']);

        self::assertSame('app.user-repository/find-user', $aliasResolve['structuredContent']['definition']['namespace'] . '/' . $aliasResolve['structuredContent']['definition']['name']);
        self::assertContains($project . '/src/app/uses_repo.phel', array_column($aliasReferences['structuredContent']['references'], 'uri'));
    }

    public function test_a_noisy_config_reaches_neither_the_protocol_stream_nor_the_tools(): void
    {
        $project = $this->project();
        file_put_contents($project . '/phel-config.php', "<?php\necho \"config says hi\\n\";\n" . substr((string) file_get_contents($project . '/phel-config.php'), 6));

        // mcp() checks that every stdout line is a JSON-RPC message.
        $run = $this->mcp([
            $this->call(1, 'explain', ['code' => 'PHEL001']),
            $this->call(2, 'lint', ['paths' => ['src']]),
        ], $project);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame('PHEL001', $run['lines'][0]['result']['structuredContent']['code'] ?? null, json_encode($run['lines'][0], JSON_THROW_ON_ERROR));
        self::assertFalse($run['lines'][1]['result']['isError']);
        self::assertStringContainsString('config says hi', (string) $run['stderr']);
    }

    public function test_a_dependency_that_throws_while_loading_is_reported_at_its_line(): void
    {
        $project = $this->project();
        file_put_contents($project . '/src/app/broken.phel', "(ns app.broken)\n\n(defn ok [] 1)\n(throw (new \\Exception \"load failed\"))\n");

        $run = $this->mcp([$this->call(1, 'eval', ['code' => "(ns user (:require app.broken))\n(app.broken/ok)", 'timeoutSeconds' => self::COLD_PROJECT_TIMEOUT])], $project);

        $error = $run['lines'][0]['result']['structuredContent'];
        self::assertSame('load failed', $error['error']);
        self::assertStringEndsWith('broken.phel', (string) $error['file']);
        self::assertSame(4, $error['line']);
    }

    public function test_paths_outside_the_project_are_refused(): void
    {
        $project = $this->project();
        file_put_contents(dirname($project) . '/' . basename($project) . '-secret.env', 'SECRET=1');
        $this->cleanup[] = dirname($project) . '/' . basename($project) . '-secret.env';

        $run = $this->mcp([
            $this->call(1, 'analyze', ['path' => '../' . basename($project) . '-secret.env']),
            $this->call(2, 'test', ['paths' => ['..']]),
            $this->call(3, 'lint', ['paths' => [sys_get_temp_dir()]]),
        ], $project);

        foreach ($run['lines'] as $line) {
            self::assertTrue($line['result']['isError']);
            self::assertStringContainsString('outside the project directory', (string) $line['result']['structuredContent']['error']);
            self::assertStringNotContainsString('SECRET', json_encode($line, JSON_THROW_ON_ERROR));
        }
    }

    public function test_project_dir_serves_a_project_from_another_directory(): void
    {
        $project = $this->project();
        $elsewhere = sys_get_temp_dir();
        $code = "(ns user (:require app.calc :as c))\n(c/add 2 3)";

        $withOption = $this->mcp([$this->call(1, 'eval', ['code' => $code, 'timeoutSeconds' => self::COLD_PROJECT_TIMEOUT])], $elsewhere, null, ['--project-dir', $project]);
        $fromSubdirectory = $this->mcp([$this->call(1, 'eval', ['code' => $code, 'timeoutSeconds' => self::COLD_PROJECT_TIMEOUT])], $project . '/src/app');

        self::assertSame('5', $withOption['lines'][0]['result']['structuredContent']['value'] ?? null, json_encode($withOption, JSON_THROW_ON_ERROR));
        self::assertSame('5', $fromSubdirectory['lines'][0]['result']['structuredContent']['value'] ?? null, json_encode($fromSubdirectory, JSON_THROW_ON_ERROR));
    }

    public function test_project_dir_loads_the_project_autoloader_and_keeps_its_output_off_stdout(): void
    {
        $project = $this->project();
        file_put_contents(
            $project . '/vendor/autoload.php',
            sprintf("<?php\necho \"autoload says hi\\n\";\nfunction phel_mcp_test_src_dirs(): array { return ['src']; }\nreturn require '%s/vendor/autoload.php';\n", $this->repoRoot()),
        );
        file_put_contents(
            $project . '/phel-config.php',
            "<?php\nreturn new \\Phel\\Config\\PhelConfig()\n    ->withSrcDirs(phel_mcp_test_src_dirs())->withTestDirs(['tests'])->withVendorDir('');\n",
        );

        // mcp() checks that every stdout line is a JSON-RPC message.
        $run = $this->mcp([$this->call(1, 'explain', ['code' => 'PHEL001'])], sys_get_temp_dir(), null, ['--project-dir', $project]);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame('PHEL001', $run['lines'][0]['result']['structuredContent']['code'] ?? null, json_encode($run, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('autoload says hi', (string) $run['stderr']);
    }

    public function test_project_dir_works_when_the_script_path_is_relative(): void
    {
        $project = $this->project();
        $stdin = json_encode($this->call(1, 'explain', ['code' => 'PHEL001']), JSON_THROW_ON_ERROR) . "\n";
        $env = [...getenv(), 'PHEL_OPCACHE_REEXEC' => '1'];
        unset($env['PHEL_OPCACHE_REEXEC_DONE']);

        $result = Subprocess::run([PHP_BINARY, 'bin/phel', 'mcp', '--project-dir', $project], $this->repoRoot(), $stdin, $env, 1);

        self::assertSame(0, $result->exitCode, $result->stderr);
        $reply = json_decode(trim($result->stdout), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('PHEL001', $reply['result']['structuredContent']['code'] ?? null, $result->stdout . $result->stderr);
    }

    public function test_a_project_dir_that_is_not_a_directory_exits_2(): void
    {
        $result = Subprocess::run([PHP_BINARY, $this->repoRoot() . '/bin/phel', 'mcp', '--project-dir', '/no/such/dir'], $this->repoRoot(), '');

        self::assertSame(2, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertStringContainsString('--project-dir "/no/such/dir" is not a directory', $result->stderr);
    }
}
