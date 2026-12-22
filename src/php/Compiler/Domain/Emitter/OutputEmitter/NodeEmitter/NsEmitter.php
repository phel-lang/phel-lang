<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\NsNode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitterInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Munge;

use function addslashes;
use function assert;
use function count;
use function dirname;
use function is_file;
use function sprintf;

/**
 * @internal
 */
final class NsEmitter implements NodeEmitterInterface
{
    use NsStateDefinitionsEmitterTrait;
    use WithOutputEmitterTrait;

    public function emit(AbstractNode $node): void
    {
        assert($node instanceof NsNode);

        $this->emitNamespace($node);
        $this->emitRequireFiles($node);
        $this->emitRequiredNamespaces($node);
        $this->emitCurrentNamespace($node);
    }

    private function emitNamespace(NsNode $node): void
    {
        // Both FILE and CACHE modes need the PHP namespace declaration for
        // struct classes, which are emitted inline into the enclosing namespace.
        $this->outputEmitter->declarePhpNamespaceOnce(
            $node->getNamespace(),
            $node->getStartSourceLocation(),
        );
    }

    private function emitRequireFiles(NsNode $node): void
    {
        if ($this->outputEmitter->getOptions()->isFileEmitMode()) {
            foreach ($node->getRequireFiles() as $path) {
                $this->outputEmitter->emitStr('require_once ', $node->getStartSourceLocation());
                $this->outputEmitter->emitLiteral($path);
                $this->outputEmitter->emitLine(';', $node->getStartSourceLocation());
            }
        }
    }

    private function emitRequiredNamespaces(NsNode $node): void
    {
        if ($this->outputEmitter->getOptions()->isFileEmitMode()) {
            foreach ($node->getRequireNs() as $ns) {
                $depth = count(explode('.', $node->getNamespace())) - 1;
                $filename = str_replace('\\', '/', $this->outputEmitter->mungeEncodePhpNs($ns->getName()));
                $relativePath = str_repeat('/..', $depth) . '/' . $filename . '.php';
                $absolutePath = "__DIR__ . '" . $relativePath . "'";

                $this->outputEmitter->emitLine(
                    'require_once ' . $absolutePath . ';',
                    $ns->getStartLocation(),
                );
            }
        } elseif ($this->outputEmitter->getOptions()->isCacheEmitMode()) {
            // In cache mode, don't emit any dependency loading code.
            // Dependencies are loaded in order by the test framework.
        } else {
            // Resolve the project's source directories whenever this is *not* a
            // build. The gate used to be `*repl-mode*`, which only `phel repl`
            // sets, so `phel eval` and the nREPL server searched an empty path
            // and every `(:require my.ns)` of a project namespace silently
            // loaded nothing (#2886). Build mode is the right discriminator:
            // Build resolves dependencies itself before evaluating each file, and
            // scanning again there picks the same namespace up twice.
            $this->outputEmitter->emitLine('$__phelBuildFacade = new \\Phel\\Build\\BuildFacade();');
            $this->outputEmitter->emitLine('$__phelSrcDirs = [];');
            $this->outputEmitter->emitLine('if (!\\Phel\\Build\\BuildFacade::isBuildMode()) {');
            $this->outputEmitter->increaseIndentLevel();
            $this->outputEmitter->emitLine('$__phelSrcDirs = (new \\Phel\\Command\\CommandFacade())->getAllPhelDirectories();');
            $this->outputEmitter->emitLine('$__phelCwd = getcwd();');
            $this->outputEmitter->emitLine('if ($__phelCwd !== false) { $__phelSrcDirs[] = $__phelCwd; }');
            $this->outputEmitter->decreaseIndentLevel();
            $this->outputEmitter->emitLine('}');

            foreach ($node->getRequireNs() as $ns) {
                // A lookup can read every directory that has sources.
                $this->outputEmitter->emitLine("if (!\\Phel::isNamespaceLoaded('" . addslashes($ns->getName()) . "')) {");
                $this->outputEmitter->increaseIndentLevel();
                $this->outputEmitter->emitLine(
                    '$__phelNsInfos = $__phelBuildFacade->getDependenciesForNamespace($__phelSrcDirs, ['
                    . "'" . addslashes($ns->getName()) . "'"
                    . ']);',
                );
                $this->emitMissingNamespaceGuard($node, $ns);
                $this->outputEmitter->emitLine('foreach ($__phelNsInfos as $__phelNsInfo) {');
                $this->outputEmitter->increaseIndentLevel();
                // `getNamespace()` is the canonical Phel form (`my-app.lib`);
                // registry keys are munged (`my_app.lib`). Comparing them
                // directly made every kebab-case namespace look unloaded, so
                // each require re-evaluated its file and re-ran its top level.
                $this->outputEmitter->emitLine('if (!\\Phel::isNamespaceLoaded($__phelNsInfo->getNamespace())) {');
                $this->outputEmitter->increaseIndentLevel();
                // Build mode stays: a required file reads `*build-mode*` at its
                // top level to skip non-build side effects, and
                // `RequireBuildModeTest` pins that.
                //
                // `*loading-dependencies*` is set alongside it to say *why*
                // build mode is on here. Build mode alone also licenses the
                // emitter to pin global call sites into `static $__phel_call_N`
                // slots, which is sound only when redefinitions are not
                // expected. A runtime dependency load does not meet that, and
                // the pinned artifact was written to the ordinary cache for
                // later processes to reuse, so every later `with-redefs` was
                // ignored (#3015). `MethodEmitter` reads this flag to decline.
                //
                // `finally` so a throwing dependency cannot leave either flag
                // set for the rest of the process.
                $this->outputEmitter->emitLine('$__phelPrevLoading = \\Phel\\Build\\BuildFacade::enterDependencyLoad();');
                $this->outputEmitter->emitLine('\\Phel\\Build\\BuildFacade::enableBuildMode();');
                $this->outputEmitter->emitLine('try {');
                $this->outputEmitter->increaseIndentLevel();
                $this->outputEmitter->emitLine('$__phelBuildFacade->evalFile($__phelNsInfo->getFile());');
                $this->outputEmitter->decreaseIndentLevel();
                $this->outputEmitter->emitLine('} finally {');
                $this->outputEmitter->increaseIndentLevel();
                $this->outputEmitter->emitLine('\\Phel\\Build\\BuildFacade::disableBuildMode();');
                $this->outputEmitter->emitLine('\\Phel\\Build\\BuildFacade::leaveDependencyLoad($__phelPrevLoading);');
                $this->outputEmitter->decreaseIndentLevel();
                $this->outputEmitter->emitLine('}');
                $this->outputEmitter->emitLine('\\Phel\\Compiler\\Infrastructure\\GlobalEnvironmentSingleton::getInstance()->setNs("' . addslashes($node->getNamespace()) . '");');
                $this->outputEmitter->decreaseIndentLevel();
                $this->outputEmitter->emitLine('}');
                $this->outputEmitter->decreaseIndentLevel();
                $this->outputEmitter->emitLine('}');
                $this->outputEmitter->decreaseIndentLevel();
                $this->outputEmitter->emitLine('}');
            }
        }
    }

    /**
     * A seed that resolves to no file comes back as an empty list, and the loop
     * below then does nothing at all, so a typo'd or missing `(:require ...)`
     * used to be indistinguishable from a successful one: the program ran on
     * until the first use of a definition that was never loaded, and reported
     * `Cannot resolve symbol` at the call site instead (#2891). `phel.repl`'s
     * own `require` has always checked this; the `ns` form did not.
     */
    private function emitMissingNamespaceGuard(NsNode $node, Symbol $ns): void
    {
        // Build resolves dependencies itself and deliberately leaves the
        // search path empty here (#2886), so every seed would look missing.
        // The rest (an already-loaded namespace, a bundled `phel.*` one, a
        // `clojure.*` remap) is Build's call, made only on this miss path.
        $this->outputEmitter->emitLine(sprintf(
            "if (\$__phelNsInfos === [] && !\\Phel\\Build\\BuildFacade::isBuildMode() && (\$__phelMissingNs = \$__phelBuildFacade->unresolvedRequireError('%s', '%s', '%s', \$__phelSrcDirs)) !== null) {",
            addslashes(Munge::canonicalNs($ns->getName())),
            addslashes(Munge::canonicalNs($node->getNamespace())),
            addslashes($ns->getStartLocation()?->getFile() ?? ''),
        ));
        $this->outputEmitter->increaseIndentLevel();
        $this->outputEmitter->emitLine('throw $__phelMissingNs;', $ns->getStartLocation());
        $this->outputEmitter->decreaseIndentLevel();
        $this->outputEmitter->emitLine('}');
    }

    private function emitCurrentNamespace(NsNode $node): void
    {
        if (!$this->outputEmitter->getOptions()->isFileEmitMode()) {
            $this->outputEmitter->emitLine(
                '\Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton::getInstance()->setNs("' . addslashes($node->getNamespace()) . '");',
                $node->getStartSourceLocation(),
            );
        }

        $file = $node->getStartSourceLocation()?->getFile() ?? '';
        if ($this->outputEmitter->getOptions()->isStatementEmitMode() && is_file($file)) {
            // An editor or `load-file` can run another copy of a loaded namespace.
            $this->outputEmitter->emitStr('\Phel\Shared\NamespaceFiles::start(');
            $this->outputEmitter->emitLiteral($node->getNamespace());
            $this->outputEmitter->emitStr(', ');
            $this->outputEmitter->emitLiteral(dirname($file));
            $this->outputEmitter->emitLine(');');
        }

        $this->emitFileAndNsDefinitions($node->getNamespace(), $file);
    }
}
