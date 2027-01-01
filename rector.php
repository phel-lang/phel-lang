<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Isset_\IssetOnPropertyObjectToPropertyExistsRector;
use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\CodingStyle\Rector\String_\UseClassKeywordForClassNameResolutionRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Expression\RemoveDeadStmtRector;
use Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessUnionReturnDocblockRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php84\Rector\Foreach_\ForeachToArrayAllRector;
use Rector\Php85\Rector\Class_\WakeupToUnserializeRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector;
use Rector\Privatization\Rector\MethodCall\PrivatizeLocalGetterToPropertyRector;
use Rector\Privatization\Rector\Property\PrivatizeFinalClassPropertyRector;
use Rector\TypeDeclaration\Rector\ClassMethod\KnownMagicClassMethodTypeRector;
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
        // Rector does not know PHP 8.5's `(void)` cast and treats it as a
        // dead statement, so it strips the very thing that tells `#[NoDiscard]`
        // the discard is deliberate. Removing it costs 11x on the subject,
        // because every call then emits a warning. Scoped to the whole
        // benchmark tree: a subject that measures one operation on a fixed
        // receiver always discards, so this is not a one file exception.
        // See #3303.
        RemoveDeadStmtRector::class => [
            __DIR__ . '/tests/php/Benchmark',
        ],
        ReturnTypeFromStrictConstantReturnRector::class => [
            __DIR__ . '/tests/php/Unit/Interop/Generator/CompiledPhpMethodBuilderTest.php',
        ],
        UseClassKeywordForClassNameResolutionRector::class => [
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/LiteralEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/DefEmitter',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/GlobalVarEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/LoadEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/MapEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/MethodEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/NsEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/SetVarEmitter.php',
            __DIR__ . '/src/php/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/VectorEmitter.php',
            __DIR__ . '/tests/php/Unit/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/ApplyEmitterTest.php',
            __DIR__ . '/tests/php/Unit/Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/FnAsClassEmitterTest.php',
        ],
        // The rule also cuts class names out of longer strings. In the emitter
        // and in tests those strings are compiled PHP and expected output,
        // which must stay readable; the emitter may not import other modules.
        StringClassNameToClassConstantRector::class => [
            __DIR__ . '/src/php/Compiler/Domain/Emitter',
            __DIR__ . '/tests/php',
        ],
        // Error reports show the cause before the exception, so PHP's own message
        // about the generator would replace the one written for the user.
        ThrowWithPreviousExceptionRector::class => [
            __DIR__ . '/src/php/Lang/Collections/LazySeq/LazySeq.php',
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
        // This rule treats `@return self<T>|null` as redundant with a
        // native `?self` return type, dropping the generics PHPStan needs
        // (missingType.generics) across the Lang collections.
        RemoveUselessUnionReturnDocblockRector::class,
    ])
    // Reads the PHP version from `composer.json`. Rector's version constants
    // still exist, but they load an empty file.
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        privatization: true,
        phpunitCodeQuality: true,
    )
    // The rules for the PHPUnit versions that `composer.json` allows (#3133).
    ->withComposerBased(phpunit: true)
    ->withImportNames(removeUnusedImports: true);
