<?php

declare(strict_types=1);

namespace Phel\Formatter\Domain\Rules\Pair;

use Phel\Lang\SourceLocation;
use Phel\Shared\Parser\Node\CommaNode;
use Phel\Shared\Parser\Node\NewlineNode;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\TriviaNodeInterface;
use Phel\Shared\Parser\Node\WhitespaceNode;

use function array_slice;
use function count;
use function mb_strlen;

/**
 * Pads horizontal whitespace between key/value pair children so values line up
 * under a common column (longest key + 1 space). Only touches pairs that span
 * multiple lines and have a simple (no newline/comment) gap between key and
 * value.
 *
 * @internal
 */
final readonly class PairAligner
{
    /**
     * Returns $children unchanged unless the pairs span multiple lines and have
     * a uniform single-line key column to align under.
     *
     * @param list<NodeInterface> $children
     * @param int                 $skipValueCount      Number of leading
     *                                                 non-trivia children to
     *                                                 exclude before pairing
     *                                                 starts (e.g. the form head)
     * @param bool                $allowTrailingSingle Whether an odd trailing
     *                                                 value is permitted and
     *                                                 dropped from pairing
     *                                                 (e.g. a `cond` default)
     *
     * @return list<NodeInterface>
     */
    public function align(array $children, int $skipValueCount, bool $allowTrailingSingle): array
    {
        $pairs = $this->findPairs($children, $skipValueCount, $allowTrailingSingle);
        if ($pairs === [] || !$this->spansMultipleLines($children, $pairs)) {
            return $children;
        }

        $maxKeyWidth = $this->maxKeyWidth($children, $pairs);
        if ($maxKeyWidth === null) {
            return $children;
        }

        return $this->rebuild($children, $pairs, $maxKeyWidth);
    }

    /**
     * @param list<NodeInterface> $children
     *
     * @return list<array{int, int}>
     */
    private function findPairs(array $children, int $skipValueCount, bool $allowTrailingSingle): array
    {
        $valueIndices = [];
        foreach ($children as $i => $child) {
            if (!$child instanceof TriviaNodeInterface) {
                $valueIndices[] = $i;
            }
        }

        // Skip the leading non-trivia children (e.g. the form head/keyword)
        // that are not part of the key/value pairs.
        $pairIndices = array_slice($valueIndices, $skipValueCount);
        if ($allowTrailingSingle && count($pairIndices) % 2 === 1) {
            array_pop($pairIndices);
        }

        // Need at least two complete pairs (4 values) for alignment to matter;
        // an odd count means the values are not key/value pairs at all.
        if (count($pairIndices) % 2 !== 0 || count($pairIndices) < 4) {
            return [];
        }

        $pairs = [];
        for ($i = 0, $n = count($pairIndices); $i < $n; $i += 2) {
            $pairs[] = [$pairIndices[$i], $pairIndices[$i + 1]];
        }

        return $pairs;
    }

    /**
     * @param list<NodeInterface>   $children
     * @param list<array{int, int}> $pairs
     */
    private function spansMultipleLines(array $children, array $pairs): bool
    {
        for ($p = 1, $n = count($pairs); $p < $n; ++$p) {
            $prevVal = $pairs[$p - 1][1];
            $curKey = $pairs[$p][0];
            for ($k = $prevVal + 1; $k < $curKey; ++$k) {
                if ($children[$k] instanceof NewlineNode) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<NodeInterface>   $children
     * @param list<array{int, int}> $pairs
     */
    private function maxKeyWidth(array $children, array $pairs): ?int
    {
        $max = 0;
        foreach ($pairs as [$keyIdx]) {
            $code = $children[$keyIdx]->getCode();
            if (str_contains($code, "\n")) {
                return null;
            }

            $width = mb_strlen($code, 'UTF-8');
            if ($width > $max) {
                $max = $width;
            }
        }

        return $max;
    }

    /**
     * @param list<NodeInterface>   $children
     * @param list<array{int, int}> $pairs
     *
     * @return list<NodeInterface>
     */
    private function rebuild(array $children, array $pairs, int $maxKeyWidth): array
    {
        $pairByKeyIdx = [];
        foreach ($pairs as [$keyIdx, $valIdx]) {
            $pairByKeyIdx[$keyIdx] = $valIdx;
        }

        $output = [];
        $count = count($children);
        $i = 0;
        while ($i < $count) {
            $output[] = $children[$i];
            if (isset($pairByKeyIdx[$i]) && $this->gapIsHorizontal($children, $i, $pairByKeyIdx[$i])) {
                $padWidth = $maxKeyWidth - mb_strlen($children[$i]->getCode(), 'UTF-8') + 1;
                $output[] = $this->makeWhitespace($padWidth);
                $i = $pairByKeyIdx[$i];
                continue;
            }

            ++$i;
        }

        return $output;
    }

    /**
     * @param list<NodeInterface> $children
     */
    private function gapIsHorizontal(array $children, int $keyIdx, int $valIdx): bool
    {
        for ($k = $keyIdx + 1; $k < $valIdx; ++$k) {
            $node = $children[$k];
            // The padding replaces the gap, so nothing else may be in it, such as `#_form`.
            if (!$node instanceof WhitespaceNode && !$node instanceof CommaNode) {
                return false;
            }
        }

        return true;
    }

    private function makeWhitespace(int $width): WhitespaceNode
    {
        return new WhitespaceNode(
            str_repeat(' ', $width),
            new SourceLocation('', 0, 0),
            new SourceLocation('', 0, 0),
        );
    }
}
