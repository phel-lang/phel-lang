<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Phel;
use Phel\Compiler\Application\Analyzer;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Lang\Registry;

trait AnalyzesNsFormTrait
{
    private AnalyzerInterface $analyzer;

    private GlobalEnvironment $globalEnv;

    protected function setUp(): void
    {
        Registry::getInstance()->clear();
        $this->globalEnv = new GlobalEnvironment();
        $this->analyzer = new Analyzer($this->globalEnv);

        // Seed the Registry so clojure.* → phel.* remapping finds the target namespace
        Phel::addDefinition('phel.test', '__ns_marker', true, Phel::map());
    }
}
