<?php

declare(strict_types=1);

use Phel\Config\PhelConfig;

return static fn(PhelConfig $config): PhelConfig => $config->withStripSymbolMeta(true);
