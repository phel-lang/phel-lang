<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

use RuntimeException;

/**
 * A tool config file holds something `agent-install --mcp` cannot edit without
 * risking the user's content: invalid JSON, comments, or a `phel` entry in a
 * form the editor does not recognize. The message names the manual step.
 *
 * @internal
 */
final class UnsupportedMcpConfigException extends RuntimeException {}
