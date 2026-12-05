<?php

declare(strict_types=1);

namespace Phel\Shared\Printer\TypePrinter;

use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\Cons;
use Phel\Lang\Collections\LazySeq\LazySeq;
use Phel\Lang\Collections\LazySeq\LazySeqInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;

use function count;
use function is_array;

/**
 * Reads the elements of a seq that are already realized, without running a
 * thunk or advancing a generator. An error report prints its frame arguments
 * this way, so reporting an error never runs user code again.
 */
trait RealizedElementsTrait
{
    /**
     * @return array{list<mixed>, bool} the elements, and whether more may follow
     */
    private function realizedElements(mixed $seq, int $limit): array
    {
        $values = [];
        while ($seq !== null) {
            if (count($values) >= $limit) {
                return [$values, true];
            }

            if ($seq instanceof LazySeq) {
                if (!$seq->isRealized()) {
                    return [$values, true];
                }

                $seq = $seq->realizedValue();
                continue;
            }

            if ($seq instanceof Cons) {
                $values[] = $seq->first();
                $seq = $seq->cdr();
                continue;
            }

            if ($seq instanceof ChunkedSeq) {
                $step = $seq->realizedStep();
                if ($step === null) {
                    return [$values, true];
                }

                foreach ($step[0] as $value) {
                    if (count($values) >= $limit) {
                        return [$values, true];
                    }

                    $values[] = $value;
                }

                if ($step[1] === false) {
                    return [$values, true];
                }

                $seq = $step[1];
                continue;
            }

            if ($seq instanceof LazySeqInterface
                || (!is_array($seq) && !$seq instanceof PersistentVectorInterface && !$seq instanceof PersistentListInterface)) {
                return [$values, true];
            }

            foreach ($seq as $value) {
                if (count($values) >= $limit) {
                    return [$values, true];
                }

                $values[] = $value;
            }

            return [$values, false];
        }

        return [$values, false];
    }
}
