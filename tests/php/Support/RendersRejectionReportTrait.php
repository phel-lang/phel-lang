<?php

declare(strict_types=1);

namespace PhelTest\Support;

use Phel\Shared\CompileOptions;
use Phel\Shared\Exceptions\CompilerException;

/**
 * Renders what a user reads when the compiler rejects a form. The test has a
 * `$compilerFacade`, and names the file of the form in a `SOURCE` constant.
 */
trait RendersRejectionReportTrait
{
    use RendersExceptionReportTrait;

    private function report(string $phelCode): string
    {
        try {
            $this->compilerFacade->compile($phelCode, new CompileOptions()->setSource(self::SOURCE));
        } catch (CompilerException $compilerException) {
            return $this->exceptionReport(
                $compilerException->getNestedException(),
                $compilerException->getCodeSnippet(),
            );
        }

        self::fail('Expected the compiler to reject: ' . $phelCode);
    }
}
