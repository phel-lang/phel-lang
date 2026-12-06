<?php

declare(strict_types=1);

namespace Phel\Mutate\Infrastructure\Command;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Phel\Mutate\Application\MutantWorkerSession;
use Phel\Mutate\Application\MutationRunner;
use Phel\Mutate\Domain\MemoryLimit;
use Phel\Mutate\Domain\TestsByLine;
use Phel\Mutate\MutateConfig;
use Phel\Mutate\MutateFacade;
use Phel\Mutate\MutateFactory;
use Phel\Shared\Process\WorkerFrame;
use Phel\Shared\ScalarCoercion;
use Phel\Shared\StandardError;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function fclose;
use function fopen;
use function fwrite;
use function ini_get;
use function is_array;
use function sprintf;

/**
 * Hidden subcommand: the `phel mutate` worker. Lives for the whole run and
 * answers one frame at a time over stdin/stdout ({@see WorkerFrame}):
 *
 *   {"type": "load", "files": [...], "tests": [...]}   -> {"ok": true}
 *   {"type": "baseline"}                                 -> {"ok": true, "passed": bool, "total": int, "seconds": float}
 *   {"type": "mutant", "ns", "code", "restore"}          -> {"ok": true, "verdict", "seconds", "detail"}
 *
 * A mutant that never terminates or crashes the interpreter takes the
 * worker with it; the parent notices and starts a fresh one.
 *
 * @method MutateFacade  getFacade()
 * @method MutateFactory getFactory()
 * @method MutateConfig  getConfig()
 *
 * @internal
 */
#[ServiceMap(method: 'getFacade', className: MutateFacade::class)]
#[ServiceMap(method: 'getFactory', className: MutateFactory::class)]
#[ServiceMap(method: 'getConfig', className: MutateConfig::class)]
final class MutateWorkerCommand extends Command
{
    use ServiceResolverAwareTrait;

    public const string COMMAND_NAME = '_mutate-worker';

    public const string OPT_MEMORY_LIMIT = 'memory-limit';

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Internal: mutation-testing worker. Not for direct use.')
            ->setHidden(true)
            ->addOption(self::OPT_MEMORY_LIMIT, null, InputOption::VALUE_REQUIRED, 'memory_limit for this worker.', MutateConfig::WORKER_MEMORY_LIMIT);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Stdout carries frames only, or the parent reads stray bytes as a
        // frame header. A PHP notice goes to stderr. What the project or a
        // mutant prints lands in a buffer that discards it and that project
        // code cannot end (no PHP_OUTPUT_HANDLER_REMOVABLE); frames are
        // written to php://stdout, which output buffering never sees.
        ini_set('display_errors', 'stderr');
        ob_start(static fn(): string => '', 1, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE);

        // bin/phel lifts the limit; a mutant that allocates without end must die here.
        // PHP clamps a value above max_memory_limit in name only (the old limit
        // stays in force), so ask for no more than that ceiling.
        $memoryLimit = ScalarCoercion::toString($input->getOption(self::OPT_MEMORY_LIMIT));
        if (MemoryLimit::bytes($memoryLimit) === null
            || ini_set('memory_limit', (string) MemoryLimit::ceiling($memoryLimit, ini_get('max_memory_limit'))) === false) {
            StandardError::of($output)->writeln(sprintf('<error>Invalid worker memory limit "%s".</error>', $memoryLimit));

            return self::FAILURE;
        }

        $stdin = fopen('php://stdin', 'rb');
        $stdout = fopen('php://stdout', 'wb');
        if ($stdin === false || $stdout === false) {
            return self::FAILURE;
        }

        $session = $this->getFacade()->createWorkerSession();
        try {
            while (true) {
                $frame = WorkerFrame::readBlocking($stdin);
                if ($frame === null) {
                    return self::SUCCESS;
                }

                fwrite($stdout, WorkerFrame::encode($this->answer($session, $frame)));
            }
        } finally {
            @fclose($stdin);
            @fclose($stdout);
        }
    }

    /**
     * @param array<string, mixed> $frame
     *
     * @return array<string, mixed>
     */
    private function answer(MutantWorkerSession $session, array $frame): array
    {
        try {
            return match (ScalarCoercion::toString($frame['type'] ?? null)) {
                MutationRunner::TYPE_LOAD => $this->load($session, $frame),
                MutationRunner::TYPE_BASELINE => ['ok' => true] + $session->baseline(),
                MutationRunner::TYPE_COVERAGE => $this->adoptCoverage($session, $frame),
                MutationRunner::TYPE_MUTANT => ['ok' => true] + $session->mutant(
                    ScalarCoercion::toString($frame['ns'] ?? null),
                    ScalarCoercion::toString($frame['code'] ?? null),
                    ScalarCoercion::toString($frame['restore'] ?? null),
                    ScalarCoercion::toString($frame['file'] ?? null),
                    $this->lineRange($frame['lines'] ?? null),
                ),
                default => ['ok' => false, 'error' => 'unknown frame type'],
            };
        } catch (Throwable $throwable) {
            return ['ok' => false, 'error' => $throwable->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $frame
     *
     * @return array<string, mixed>
     */
    private function adoptCoverage(MutantWorkerSession $session, array $frame): array
    {
        $raw = $frame['testsByLine'] ?? null;
        $session->adoptCoverage(is_array($raw) ? TestsByLine::fromWire($raw) : []);

        return ['ok' => true];
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function lineRange(mixed $raw): ?array
    {
        if (!is_array($raw) || !isset($raw[0], $raw[1])) {
            return null;
        }

        return [ScalarCoercion::toInt($raw[0]), ScalarCoercion::toInt($raw[1])];
    }

    /**
     * @param array<string, mixed> $frame
     *
     * @return array<string, mixed>
     */
    private function load(MutantWorkerSession $session, array $frame): array
    {
        $session->load(
            ScalarCoercion::toStringList($frame['files'] ?? null),
            ScalarCoercion::toStringList($frame['tests'] ?? null),
            ScalarCoercion::toStringList($frame['exclude'] ?? null),
        );

        return ['ok' => true];
    }
}
