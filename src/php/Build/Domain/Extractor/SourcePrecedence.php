<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Extractor;

use Phel\Shared\NamespaceFileNames;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\PathContainment;

use function array_any;
use function array_diff;
use function array_filter;
use function array_values;
use function dirname;
use function getcwd;
use function in_array;
use function is_file;
use function min;
use function strlen;
use function substr;

/**
 * Which files count when several have the same namespace. The library, installed
 * packages and what the config names come first. Then the directories that count
 * as sources only because of their names, since there is no config, and last the
 * loose files where Phel runs. The last two can be in a home directory with many
 * projects in it, and a built project has its own copy of the library.
 *
 * @internal
 */
final readonly class SourcePrecedence
{
    private const int NAMED = 0;

    private const int GUESSED = 1;

    private const int LOOSE = 2;

    /**
     * @param list<string> $named
     * @param list<string> $guessed
     */
    public function __construct(
        private array $named = [],
        private array $guessed = [],
        private PathContainment $paths = new PathContainment(),
    ) {}

    public function hasGuessedDirectories(): bool
    {
        return $this->guessed !== [];
    }

    /**
     * @param list<string> $directories
     *
     * @return list<string>
     */
    public function withoutGuessed(array $directories): array
    {
        return array_values(array_diff($directories, $this->guessed));
    }

    /**
     * Whether a guessed directory has a file at the path of the namespace.
     */
    public function isReplaced(string $namespace): bool
    {
        return array_any($this->replacements($namespace), static fn(string $path): bool => is_file($path));
    }

    /**
     * What the result depends on besides the directories. A new config can name
     * the ones that were guessed before.
     *
     * @param list<string> $directories
     *
     * @return list<string>
     */
    public function keyFor(array $directories): array
    {
        return $this->looseDirectory($directories) === null
            ? $this->guessed
            : [...$this->guessed, 'loose'];
    }

    /**
     * Leaves out each file whose namespace is in a better place, too. In a
     * guessed directory a file with the path of its namespace is there to
     * replace that one, so it stays.
     *
     * @param list<NamespaceInformation> $infos
     * @param list<string>               $directories where they are from
     *
     * @return list<NamespaceInformation>
     */
    public function apply(array $infos, array $directories): array
    {
        $loose = $this->looseDirectory($directories);
        if ($this->guessed === [] && $loose === null) {
            return $infos;
        }

        $best = [];
        foreach ($infos as $info) {
            if ($info->isPrimaryDefinition()) {
                $namespace = $info->getNamespace();
                $best[$namespace] = min($best[$namespace] ?? self::LOOSE, $this->rank($info->getFile(), $loose));
            }
        }

        return array_values(array_filter($infos, function (NamespaceInformation $info) use ($best, $loose): bool {
            $rank = $this->rank($info->getFile(), $loose);

            return $rank <= ($best[$info->getNamespace()] ?? $rank)
                || ($rank === self::GUESSED && $this->isReplacement($info));
        }));
    }

    private function rank(string $file, ?string $loose): int
    {
        return match (true) {
            $this->isUnderAny($file, $this->named) => self::NAMED,
            $this->isUnderAny($file, $this->guessed) => self::GUESSED,
            $loose !== null && $this->paths->isUnder($file, $loose) => self::LOOSE,
            // A directory that the user typed.
            default => self::NAMED,
        };
    }

    /**
     * @param list<string> $directories
     */
    private function isUnderAny(string $file, array $directories): bool
    {
        return array_any($directories, fn(string $directory): bool => $this->paths->isUnder($file, $directory));
    }

    /**
     * The path of the namespace, or of a part in the directory with its name.
     */
    private function isReplacement(NamespaceInformation $info): bool
    {
        return array_any(
            $this->replacements($info->getNamespace()),
            fn(string $path): bool => $this->paths->isUnder($info->getFile(), $info->isPrimaryDefinition() ? $path : substr($path, 0, -strlen('.phel'))),
        );
    }

    /**
     * Where a guessed directory would have the file of the namespace. In
     * `src/phel`, too, that is `src/phel/walk.phel` for `phel.walk`.
     *
     * @return list<string>
     */
    private function replacements(string $namespace): array
    {
        $paths = [];
        foreach ($this->guessed as $directory) {
            foreach ([$directory, dirname($directory)] as $root) {
                foreach (NamespaceFileNames::of($namespace) as $name) {
                    $paths[] = $root . '/' . $name;
                }
            }
        }

        return array_values(array_filter($paths, fn(string $path): bool => $this->isUnderAny($path, $this->guessed)));
    }

    /**
     * @param list<string> $directories
     */
    private function looseDirectory(array $directories): ?string
    {
        $workingDirectory = getcwd();

        return $workingDirectory !== false
            && in_array($workingDirectory, $directories, true)
            && !$this->isUnderAny($workingDirectory, $this->named) ? $workingDirectory : null;
    }
}
