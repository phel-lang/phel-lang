<?php

declare(strict_types=1);

namespace Phel\Shared\Parser\Node;

use Phel\Lang\SourceLocation;

final class CommentMacroNode implements TriviaNodeInterface
{
    // Older serialized nodes have no trivia field and need this property default.
    private string $trivia = '';

    public function __construct(
        private readonly NodeInterface $node,
        private readonly SourceLocation $startLocation,
        string $trivia = '',
    ) {
        if ($trivia !== '') {
            $this->trivia = $trivia;
        }
    }

    public function getCode(): string
    {
        return '#_' . $this->trivia . $this->node->getCode();
    }

    public function getStartLocation(): SourceLocation
    {
        return $this->startLocation;
    }

    public function getEndLocation(): SourceLocation
    {
        return $this->node->getEndLocation();
    }
}
