<?php

declare(strict_types=1);

namespace PhelTest\Unit\Architecture;

use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentRegistry;
use Phel\Compiler\Domain\Deprecation\DeprecationWarnings;
use Phel\Compiler\Domain\Diagnostic\CompilerWarnings;
use Phel\Compiler\Domain\Diagnostic\ErrorNotice;
use Phel\Compiler\Domain\Evaluator\RequireEvaluator;
use Phel\Compiler\Infrastructure\Service\DebugLineTap;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function array_diff;
use function array_keys;
use function implode;
use function preg_match;
use function sprintf;
use function str_replace;

/**
 * Static state outlives the object that wrote it, so a test or a long-lived
 * process (REPL, LSP, watch) can read what an earlier compile left behind.
 * Every static property of the Compiler module is listed here with the reason
 * it is safe. A new one fails this test until it is listed, which is the moment
 * to ask whether it could be an instance field wired through the Factory.
 */
final class CompilerStaticStateTest extends TestCase
{
    use ScansPhpSourcesTrait;

    /** A stateless object kept to spare an allocation: nothing to reset. */
    private const string SHARED_INSTANCE = 'shared instance';

    /** Derived from inputs that never change in a process: never stale. */
    private const string MEMO = 'memo';

    /** A depth or a stack that every writer restores in a `finally`. */
    private const string SCOPE = 'scope';

    /** Process-wide state that carries a public static reset, named in the entry. */
    private const string RESETTABLE = 'resettable';

    /**
     * `File::$property` => [kind, reason, or for RESETTABLE the reset callable].
     *
     * @var array<string, array{string, string}>
     */
    private const array STATIC_PROPERTIES = [
        'Domain/Analyzer/Environment/AmbiguousBareHostWarner.php::$instance' => [self::SHARED_INSTANCE, 'no fields'],
        'Domain/Analyzer/Environment/BackslashSeparatorDeprecator.php::$instance' => [self::SHARED_INSTANCE, 'no fields'],
        'Domain/Analyzer/Environment/ClassShadowWarner.php::$instance' => [self::SHARED_INSTANCE, 'no fields'],
        'Domain/Analyzer/Environment/DeprecatedDefinitionWarner.php::$instance' => [self::SHARED_INSTANCE, 'no fields'],
        'Domain/Analyzer/Environment/ReferShadowWarner.php::$instance' => [self::SHARED_INSTANCE, 'no fields'],
        'Domain/Analyzer/BundledSymbolIndex.php::$cache' => [self::MEMO, 'public names of the bundled stdlib, keyed by its directory'],
        'Domain/Analyzer/TypeAnalyzer/SpecialForm/DefaultLangAliasesRegistrar.php::$cachedPairs' => [self::MEMO, 'symbol pairs built from a constant table'],
        'Domain/Emitter/OutputEmitter/FixedAritySlots.php::$declared' => [self::MEMO, 'which invokeArityN a fn class declares, keyed by class name'],
        'Domain/Emitter/OutputEmitter/PhelCoreCall.php::$answers' => [self::MEMO, 'a WeakMap keyed by the AST node, freed with it'],
        'Domain/Deprecation/DeprecationWarnings.php::$normalizedPaths' => [self::MEMO, 'realpath of a source path'],
        'Domain/Analyzer/ReferCheckScope.php::$suspended' => [self::SCOPE, 'depth of without()'],
        'Domain/Analyzer/TypeAnalyzer/SpecialForm/TypeTagGuard.php::$declaring' => [self::SCOPE, 'structs under analysis'],
        'Domain/Deprecation/DeprecationWarnings.php::$muted' => [self::SCOPE, 'depth of withoutNotices()'],
        'Domain/Deprecation/DeprecationWarnings.php::$recording' => [self::SCOPE, 'one frame per compile being recorded'],
        'Domain/Deprecation/DeprecationWarnings.php::$enabled' => [self::RESETTABLE, DeprecationWarnings::class . '::reset'],
        'Domain/Deprecation/DeprecationWarnings.php::$seen' => [self::RESETTABLE, DeprecationWarnings::class . '::reset'],
        'Domain/Deprecation/DeprecationWarnings.php::$raised' => [self::RESETTABLE, DeprecationWarnings::class . '::reset'],
        'Domain/Diagnostic/CompilerWarnings.php::$seen' => [self::RESETTABLE, CompilerWarnings::class . '::reset'],
        'Domain/Diagnostic/ErrorNotice.php::$stream' => [self::RESETTABLE, ErrorNotice::class . '::reset'],
        'Domain/Evaluator/RequireEvaluator.php::$processCache' => [self::RESETTABLE, RequireEvaluator::class . '::clearCache'],
        'Domain/Analyzer/Environment/GlobalEnvironmentRegistry.php::$instance' => [self::RESETTABLE, GlobalEnvironmentRegistry::class . '::set'],
        'Infrastructure/Service/DebugLineTap.php::$instance' => [self::RESETTABLE, DebugLineTap::class . '::disable'],
    ];

    public function test_every_static_property_of_the_compiler_is_listed(): void
    {
        $found = $this->staticProperties();
        $listed = array_keys(self::STATIC_PROPERTIES);

        self::assertSame(
            [],
            [...array_diff($found, $listed)],
            "New static state in the Compiler module. Prefer an instance field wired through the\n"
            . "Factory. If it has to be static, list it in STATIC_PROPERTIES with its kind:\n  "
            . implode("\n  ", array_diff($found, $listed)),
        );
        self::assertSame(
            [],
            [...array_diff($listed, $found)],
            "These static properties are gone. Remove them from STATIC_PROPERTIES:\n  "
            . implode("\n  ", array_diff($listed, $found)),
        );
    }

    public function test_a_shared_instance_holds_no_state(): void
    {
        foreach (self::STATIC_PROPERTIES as $entry => [$kind]) {
            if ($kind !== self::SHARED_INSTANCE) {
                continue;
            }

            $class = new ReflectionClass($this->classOf($entry));
            foreach ($class->getProperties() as $property) {
                self::assertTrue(
                    $property->isStatic(),
                    sprintf(
                        '%s::$%s makes the shared instance stateful: it would carry one compile into the next.',
                        $class->getName(),
                        $property->getName(),
                    ),
                );
            }
        }
    }

    public function test_resettable_state_names_a_reset_that_exists(): void
    {
        foreach (self::STATIC_PROPERTIES as $entry => [$kind, $reset]) {
            if ($kind !== self::RESETTABLE) {
                continue;
            }

            [$class, $method] = explode('::', $reset);
            self::assertTrue(
                class_exists($class) && new ReflectionClass($class)->hasMethod($method)
                    && new ReflectionClass($class)->getMethod($method)->isStatic()
                    && new ReflectionClass($class)->getMethod($method)->isPublic(),
                sprintf('%s names the reset %s, which is not a public static method.', $entry, $reset),
            );
        }
    }

    public function test_every_entry_has_a_known_kind_and_a_reason(): void
    {
        foreach (self::STATIC_PROPERTIES as $entry => [$kind, $reason]) {
            self::assertContains($kind, [self::SHARED_INSTANCE, self::MEMO, self::SCOPE, self::RESETTABLE], $entry);
            self::assertNotSame('', $reason, $entry);
        }
    }

    /**
     * @return list<string> `File::$property` for every static property declared under the Compiler module
     */
    private function staticProperties(): array
    {
        $found = [];
        foreach ($this->phpFilesIn('src/php/Compiler') as $relative => $contents) {
            foreach (explode("\n", $contents) as $line) {
                if (preg_match('/^\s*(?:private|protected|public)\s+(?:readonly\s+)?static\s+[^(=;]*(\$\w+)\s*(?:=|;)/', $line, $matches) === 1) {
                    $found[] = $relative . '::' . $matches[1];
                }
            }
        }

        return $found;
    }

    /**
     * @return class-string
     */
    private function classOf(string $entry): string
    {
        $file = explode('::', $entry)[0];
        $class = 'Phel\\Compiler\\' . str_replace(['/', '.php'], ['\\', ''], $file);
        self::assertTrue(class_exists($class), $class);

        return $class;
    }
}
