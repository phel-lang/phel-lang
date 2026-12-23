<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

use function in_array;

/**
 * The hashes of every skill file that 0.35.0 to 1.0.0 shipped. Those releases
 * recorded only the docs they wrote. Every later one records its skill files as
 * well, so this list never grows.
 *
 * @internal
 */
final class UnrecordedSkills
{
    private const array HASHES = [
        '964e270aa2ded6a0d1ab1e6be9f37b1e',
        '012f5e9ee6fb680abc3c1c4b8d52e002',
        '599e526b61756285dd64f7ec06a1f6b5',
        '2ad742d6d1a4c94a5c50aa9429c6559b',
        'e6e6e1b3460114d315efe59168b95d43',
        'e0a5deb122020120b5ce4a73e6b6cea4',
        'd53b7a29886fd7352282038e0535fc80',
        '592400e17863e27b73b517ae37554d17',
        '8e2d0929d00ed904787871e683746989',
        '7d9de2c2805ae80ba77f69001f6a1a8b',
        '0ad0ebf21c1870a7387f3a928d4c1500',
        'cd5d337eec307759316f0e11aec1563b',
        'd06d518edc72840f80c002a860b5c7a1',
        '2cc1720f68cc54f61c76af97521f87ac',
        'bf2340e137390e038865fa4b6f9f9a7e',
        '1df328dd3ea3b57d8ca0fefbedcb30fa',
        '5c743aca417f7e24a31368a49b5f11b1',
        'd6c6e814ace01dfa21d90b14550758f2',
        'fb22982c9ab93fa58608ac63425e6f62',
        'f4d56aa8dc97e1f9e5d5c3feb1ca13d9',
        '4e8d1d486d01356fbd41cbca40d46a43',
        'f383b4f4ca244020b40a8dd96e80154f',
        '041faba2f65e11a5725d2ad7dc54c6c5',
        '5207098593f5cfa1b51a9c44eb0af426',
        'db52cfa3cd5b08ee294ed28745275cd3',
        '5526db9674707e6134542b151d9a5a44',
        '2bd04a56ebece3322fb7d16596a3d052',
    ];

    public static function has(string $hash): bool
    {
        return in_array($hash, self::HASHES, true);
    }
}
