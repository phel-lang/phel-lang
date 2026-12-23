<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;

use function count;

/**
 * One class of a `(:use app.shapes.Point DateTime :as Date)` clause or of a
 * `(use ...)` form.
 *
 * @internal
 */
final readonly class ImportedClass
{
    private function __construct(
        public Symbol $class,
        public ?Symbol $alias,
    ) {}

    /**
     * @param PersistentListInterface<mixed> $clause
     *
     * @return list<self>
     */
    public static function in(PersistentListInterface $clause): array
    {
        $imports = [];
        $parts = $clause->toArray();
        $size = count($parts);
        for ($i = 1; $i < $size; ++$i) {
            $class = $parts[$i];
            if (!$class instanceof Symbol) {
                continue;
            }

            $hasOption = ($parts[$i + 1] ?? null) instanceof Keyword;
            $alias = $hasOption ? $parts[$i + 2] ?? null : null;
            $imports[] = new self($class, $alias instanceof Symbol ? $alias : null);
            $i += $hasOption ? 2 : 0;
        }

        return $imports;
    }

    /**
     * What the file calls the class.
     */
    public function name(): string
    {
        return $this->alias?->getName() ?? ClassName::short($this->class->getFullName());
    }

    public function className(): string
    {
        return ClassName::rooted($this->class->getFullName());
    }
}
