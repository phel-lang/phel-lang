<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Isset_\IssetOnPropertyObjectToPropertyExistsRector;
use Rector\CodingStyle\Rector\String_\UseClassKeywordForClassNameResolutionRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Cast\RecastingRemovalRector;
use Rector\DeadCode\Rector\Expression\RemoveDeadStmtRector;
use Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessUnionReturnDocblockRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php84\Rector\Foreach_\ForeachToArrayAllRector;
use Rector\Php85\Rector\Class_\WakeupToUnserializeRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector;
use Rector\PHPUnit\Set\PHPUnitSetList;
use Rector\Renaming\Rector\MethodCall\RenameMethodRector;
use Rector\Privatization\Rector\MethodCall\PrivatizeLocalGetterToPropertyRector;
use Rector\Privatization\Rector\Property\PrivatizeFinalClassPropertyRector;
use Rector\Set\ValueObject\LevelSetList;
use Rector\Set\ValueObject\SetList;
use Rector\TypeDeclaration\Rector\ClassMethod\KnownMagicClassMethodTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnNewRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictConstantReturnRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src/php',
        __DIR__ . '/tests/php',
    ])
    ->withSkip([
        __DIR__ . '/**/cache/*',
        __DIR__ . '/**/namespace-cache.php',
        __DIR__ . '/tests/php/*/out/*',
        __DIR__ . '/tests/php/**/out-*/*',
        __DIR__ . '/tests/php/*/PhelGenerated/*',
        __DIR__ . '/tests/php/*/gacela-class-names.php',
        __DIR__ . '/tests/php/*/gacela-custom-services.php',
        // The `foreach` here mutates a referenced `$names` parameter;
        // converting to `array_all` with an arrow fn would silently
        // drop the reference because arrow functions capture by value.
        ForeachToArrayAllRector::class => [
            __DIR__ . '/src/php/Compiler/Domain/Analyzer/Ast/Reference/LocalVarReferences.php',
        ],
        // Rector 2.6 does not know PHP 8.5's `(void)` cast and treats it as a
        // dead statement, so it strips the very thing that tells `#[NoDiscard]`
        // the discard is deliberate. Removing it costs 11x on the subject,
        // because every call then emits a warning. Scoped to the whole
        // benchmark tree: a subject that measures one operation on a fixed
        // receiver always discards, so this is not a one file exception.
        // See #3303.
        RemoveDeadStmtRector::class => [
            __DIR__ . '/tests/php/Benchmark',
            __DIR__ . '/tests/php/Unit/Lang/Collections',
        ],
        // COMPOSER_BASED renames `expectExceptionMessage()` to
        // `expectExceptionMessageIsOrContains()` once PHPUnit 13.2 is installed,
        // but the symfony/console 7.3 compat job in tests.yml resolves PHPUnit 12,
        // which lacks the new method. Drop this with console 7.3 support.
        RenameMethodRector::class => [
            __DIR__ . '/tests/php',
        ],
        // `ob_get_clean()` returns `string|false`; Rector 2.5 narrows it to
        // `string` inside these catch blocks and strips the cast, which Psalm
        // then rejects as PossiblyFalseArgument.
        RecastingRemovalRector::class => [
            __DIR__ . '/src/php/Run/Application/StructuredEvaluator.php',
        ],
        ReturnTypeFromReturnNewRector::class => [
            __DIR__ . '/tests/php/Unit/Interop/Generator/CompiledPhpMethodBuilderTest.php',
        ],
        ReturnTypeFromStrictConstantReturnRector::class => [
            __DIR__ . '/tests/php/Unit/Interop/Generator/CompiledPhpMethodBuilderTest.php',
        ],
        UseClassKeywordForClassNameResolutionRector::class => [
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/LiteralEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/DefEmitter',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/GlobalVarEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/IfEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/LoadEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/MapEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/MethodEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/NsEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/SetVarEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/VectorEmitter.php',
            __DIR__ . '/tests/php/Unit/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/ApplyEmitterTest.php',
            __DIR__ . '/tests/php/Unit/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/FnAsClassEmitterTest.php',
        ],
        // The emitter writes this string into compiled PHP, where the class
        // name needs its leading backslash; `Registry::class` has none.
        StringClassNameToClassConstantRector::class => [
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/GlobalVarEmitter.php',
        ],
        // A signal handler clears the flag this getter reads. Read as a bare
        // property, phpstan takes it for constant between two statements.
        PrivatizeLocalGetterToPropertyRector::class => [
            __DIR__ . '/src/php/Watch/Application/Watcher/AbstractShellWatcher.php',
        ],
        // A native return type on the base `__get`/`__isset` would make every
        // struct's own untyped `:php` override a fatal signature mismatch.
        KnownMagicClassMethodTypeRector::class => [
            __DIR__ . '/src/php/Lang/Collections/Struct/AbstractPersistentStruct.php',
        ],
        // The test exercises `__isset`, which `property_exists` bypasses.
        IssetOnPropertyObjectToPropertyExistsRector::class => [
            __DIR__ . '/tests/php/Unit/Lang/Collections/Struct/StructTest.php',
        ],
        // These properties are only written: holding the objects is their job,
        // so a long list is freed anchor by anchor and shutdown keeps tails alive.
        RemoveUnusedPrivatePropertyRector::class => [
            __DIR__ . '/src/php/Lang/Collections/LinkedList/ReleaseAnchorList.php',
        ],
        // `__unserialize` runs after an element's own `__wakeup`, which may read the list.
        WakeupToUnserializeRector::class => [
            __DIR__ . '/src/php/Lang/Collections/LinkedList/ReleaseAnchorList.php',
        ],
        PrivatizeFinalClassPropertyRector::class => [
            __DIR__ . '/tests/php/Unit/Printer/TypePrinter/StubStruct.php',
            __DIR__ . '/tests/php/Unit/Lang/Collections/Struct/FakeStruct.php',
            __DIR__ . '/tests/php/Unit/Lang/Collections/Struct/MungedFieldStruct.php',
            __DIR__ . '/tests/php/Unit/Lang/Collections/Struct/NumericFieldStruct.php',
            __DIR__ . '/tests/php/Unit/Lang/Collections/Struct/MutableOnlyFieldStruct.php',
            __DIR__ . '/tests/php/Unit/Lang/Collections/Struct/KeyEncoderFieldStruct.php',
            __DIR__ . '/tests/php/Unit/Lang/Collections/Struct/PlainKeyEncoderFieldStruct.php',
            __DIR__ . '/tests/php/Benchmark/Lang/Collections/Struct/FiveFieldStruct.php',
        ],
        PreferPHPUnitThisCallRector::class,
        // Rector 2.5 rule that treats `@return self<T>|null` as redundant with a
        // native `?self` return type, dropping the generics PHPStan needs
        // (missingType.generics) across the Lang collections.
        RemoveUselessUnionReturnDocblockRector::class,
    ])
    ->withSets([
        SetList::CODE_QUALITY,
        SetList::CODING_STYLE,
        SetList::DEAD_CODE,
        // STRICT_BOOLEANS is gone as of rector 2.6: the set file and its three
        // boolean rules no longer exist in the package. Its one survivor,
        // DisallowedEmptyRuleFixerRector, is in CodeQualityLevel::RULES, which
        // CODE_QUALITY above already loads, so nothing that still ships is lost.
        SetList::PRIVATIZATION,
        SetList::TYPE_DECLARATION,
        LevelSetList::UP_TO_PHP_85,
        PHPUnitSetList::PHPUNIT_CODE_QUALITY,
        // `COMPOSER_BASED`, not a pinned `PHPUNIT_<version>` set. Two reasons.
        // It reads the PHPUnit version out of `composer.json`, so the set
        // always matches what the suite actually runs: this was pinned to
        // `PHPUNIT_100` while the repo requires `^11.0|^12.0|^13.0` and runs
        // PHPUnit 13, applying the PHPUnit 10 migration rules to a codebase
        // six majors past them. And the versioned constants are not stable
        // across `rector-phpunit` releases, so a contributor whose install
        // resolves a build without them cannot run `composer test-quality` at
        // all (#3133).
        PHPUnitSetList::COMPOSER_BASED,
    ])
    ->withImportNames(removeUnusedImports: true);
