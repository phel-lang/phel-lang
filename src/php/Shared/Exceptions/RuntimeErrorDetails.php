<?php

declare(strict_types=1);

namespace Phel\Shared\Exceptions;

/**
 * The parts of a runtime error report, for a caller with a layout of its own,
 * such as the failure list of `phel test`.
 */
final readonly class RuntimeErrorDetails
{
    /**
     * @param list<string> $locations `<file>:<line>` of the frames in the user's own code, innermost first
     */
    public function __construct(
        public string $message,
        public array $locations,
        public ?string $data,
        public ?string $hint,
    ) {}
}
