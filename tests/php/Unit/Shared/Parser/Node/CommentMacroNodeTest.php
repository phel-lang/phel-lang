<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Parser\Node;

use Phel\Lang\SourceLocation;
use Phel\Shared\Parser\Node\CommentMacroNode;
use Phel\Shared\Parser\Node\NilNode;
use PHPUnit\Framework\TestCase;

use function base64_decode;
use function gzdecode;
use function unserialize;

final class CommentMacroNodeTest extends TestCase
{
    public function test_legacy_serialized_node_has_empty_trivia(): void
    {
        // Serialized by 1.0.0, before the node kept what stands behind the mark.
        $payload = 'H4sIAAAAAAAAE5VSS27CMBDNWXKCfEyRhhXqliZIbL1xnSlYcsaV7VRIiLvjCaWV2hKa3ch+P72ZFkQB+faAVu4OymMnt8oH9LJxHcpn1/dI8UVp7/ghhwpOAcQT5Nl/ORkxcdVCXd43aoy96ouH+uvXEL3ScR1dP+rrUT9ADTkZy9NiMYcfovJx47SKxhEHrcRn0I2ivdy5wWv8+r8mrIubwx+Y7M3YMVHSiRjiGG6SYA0lgoGSkdUUUjs79MTYgg3KKSwe3xWFNLXe7E0iNatzKqeeUw5S912NB8GmyzkCH8oOeLOe2suvu/mxFzY/XwDPXMGsrwIAAA==';
        $node = unserialize((string) gzdecode(base64_decode($payload, true)));

        self::assertInstanceOf(CommentMacroNode::class, $node);
        self::assertSame('#_nil', $node->getCode());
    }

    public function test_the_code_has_what_stands_behind_the_mark(): void
    {
        $location = new SourceLocation('test', 1, 0);
        $node = new CommentMacroNode(new NilNode('nil', $location, $location, null), $location, " ; why\n  ");

        self::assertSame("#_ ; why\n  nil", $node->getCode());
    }
}
