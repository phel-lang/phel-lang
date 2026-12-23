<?php

declare(strict_types=1);

namespace Phel\Compiler\Application;

use Generator;
use Phel\Compiler\Domain\Lexer\LexerInterface;
use Phel\Compiler\Domain\Parser\ParserInterface;
use Phel\Compiler\Domain\Reader\ReaderInterface;
use Phel\Lang\TypeInterface;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\TriviaNodeInterface;
use Throwable;

use function preg_match;
use function preg_match_all;
use function strlen;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * Backs {@see \Phel\Shared\Facade\CompilerFacadeInterface::readFormsWithGaps()}.
 *
 * @internal
 */
final readonly class RecoveringFormReader
{
    public function __construct(
        private LexerInterface $lexer,
        private ParserInterface $parser,
        private ReaderInterface $reader,
    ) {}

    /**
     * @return Generator<int, bool|float|int|string|TypeInterface|null, mixed, ?int>
     */
    public function readForms(string $code, string $source): Generator
    {
        $brokenLine = null;
        $line = 1;
        while (true) {
            $offset = 0;

            try {
                $tokens = $this->lexer->lexString($code, $source, $line);
                while (($node = $this->parser->parseNext($tokens)) instanceof NodeInterface) {
                    $offset += strlen($node->getCode());
                    $line = $node->getEndLocation()->getLine();
                    if ($node instanceof TriviaNodeInterface) {
                        continue;
                    }

                    try {
                        // `getAst()` is `mixed`; the reader contract is this union.
                        /** @var bool|float|int|string|TypeInterface|null $form */
                        $form = $this->reader->read($node)->getAst();
                    } catch (Throwable) {
                        $brokenLine ??= $node->getStartLocation()->getLine();
                        continue;
                    }

                    yield $form;
                }

                return $brokenLine;
            } catch (Throwable) {
                $brokenLine ??= $line;
                if (preg_match('/(?:\r?\n|\r)(?=\()/', $code, $match, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                    return $brokenLine;
                }

                $next = $match[0][1] + strlen($match[0][0]);
                $line += (int) preg_match_all('/\r?\n|\r/', substr($code, $offset, $next - $offset));
                $code = substr($code, $next);
            }
        }
    }
}
