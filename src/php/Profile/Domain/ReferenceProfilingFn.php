<?php

declare(strict_types=1);

namespace Phel\Profile\Domain;

use Phel\Lang\AbstractFn;
use ReflectionMethod;
use RuntimeException;

use function implode;
use function in_array;
use function max;
use function method_exists;
use function range;
use function sprintf;

/**
 * Makes the proxy of a function with `^:by-ref` parameters. Its writes have to
 * reach the variables of the caller, and PHP refuses a literal for a reference,
 * so the class is written for the places that take one.
 *
 * @internal
 */
final class ReferenceProfilingFn
{
    /**
     * @return list<int> the places of the arguments that the function takes by reference
     */
    public static function positions(AbstractFn $fn): array
    {
        $positions = [];
        $params = method_exists($fn, '__invoke') ? new ReflectionMethod($fn, '__invoke')->getParameters() : [];
        foreach ($params as $param) {
            if ($param->isPassedByReference() && !$param->isVariadic()) {
                $positions[] = $param->getPosition();
            }
        }

        return $positions;
    }

    /**
     * @param non-empty-list<int> $positions
     */
    public static function create(AbstractFn $inner, ProfilerSession $session, array $positions): AbstractProfilingFn
    {
        $params = [];
        foreach (range(0, max($positions)) as $position) {
            $params[] = (in_array($position, $positions, true) ? '&' : '') . '$a' . $position;
        }

        $proxy = eval(sprintf(
            'return new class($inner, $session) extends \\%s {
                public function __invoke(%s = null, mixed ...$rest): mixed
                {
                    return $this->time(\array_slice([%s, ...$rest], 0, \func_num_args()));
                }
            };',
            AbstractProfilingFn::class,
            implode(' = null, ', $params),
            implode(', ', $params),
        ));

        return $proxy instanceof AbstractProfilingFn ? $proxy : throw new RuntimeException('No proxy was made');
    }
}
