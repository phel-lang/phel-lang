<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test;

use Phel\Lang\Keyword;
use Phel\Lang\Registry;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;

use function array_any;
use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;

/**
 * The namespaces a worker can find a test in. The parent has evaluated those
 * that others require, so it can see that a library or a source file defines
 * none; the rest are the test files themselves.
 *
 * @internal
 */
final class NamespacesWithTests
{
    /**
     * @param list<NamespaceInformation> $namespaces
     * @param list<NamespaceInformation> $evaluated  the ones this process has loaded
     *
     * @return list<NamespaceInformation> the subset of `$namespaces`, in order
     */
    public static function of(array $namespaces, array $evaluated): array
    {
        $names = array_map(static fn(NamespaceInformation $info): string => $info->getNamespace(), $evaluated);
        $isEvaluated = array_fill_keys($names, true);

        return array_values(array_filter(
            $namespaces,
            static fn(NamespaceInformation $info): bool => !isset($isEvaluated[$info->getNamespace()])
                || (!LoadOrderResolver::isBundled($info->getNamespace()) && self::definesATest($info->getNamespace())),
        ));
    }

    /**
     * Reads the var, as `phel.test` does, since a program can alter its metadata.
     */
    private static function definesATest(string $namespace): bool
    {
        $registry = Registry::getInstance();
        $key = new Munge()->encodeRegistryKey($namespace);
        $test = Keyword::create('test');

        return array_any(
            array_keys($registry->getDefinitionInNamespace($key)),
            static fn(string $name): bool => ($registry->getVar($key, $name)->meta()?->find($test) ?? false) !== false,
        );
    }
}
