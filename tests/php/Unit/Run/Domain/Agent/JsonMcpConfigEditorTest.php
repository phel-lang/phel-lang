<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Domain\Agent;

use Phel\Run\Domain\Agent\JsonMcpConfigEditor;
use Phel\Run\Domain\Agent\McpServerEntry;
use Phel\Run\Domain\Agent\UnsupportedMcpConfigException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonMcpConfigEditorTest extends TestCase
{
    private JsonMcpConfigEditor $editor;

    private McpServerEntry $entry;

    protected function setUp(): void
    {
        $this->editor = new JsonMcpConfigEditor();
        $this->entry = new McpServerEntry('./vendor/bin/phel', ['mcp']);
    }

    public function test_new_file_holds_only_the_phel_entry_with_no_type_key(): void
    {
        self::assertSame(
            <<<'JSON'
{
  "mcpServers": {
    "phel": {
      "command": "./vendor/bin/phel",
      "args": ["mcp"]
    }
  }
}

JSON,
            $this->editor->withEntry('', $this->entry),
        );
    }

    public function test_a_typed_editor_writes_the_type_first_and_rewrites_an_entry_without_it(): void
    {
        $cursor = new JsonMcpConfigEditor('stdio');

        $created = $cursor->withEntry('', $this->entry);
        self::assertSame(
            ['type' => 'stdio', 'command' => './vendor/bin/phel', 'args' => ['mcp']],
            json_decode($created, true)['mcpServers']['phel'],
        );
        self::assertSame($created, $cursor->withEntry($created, $this->entry));

        $untyped = $this->editor->withEntry('', $this->entry);
        self::assertSame('', $cursor->read($untyped)?->command, 'an entry without the type reads as outdated');
        self::assertSame('stdio', json_decode($cursor->withEntry($untyped, $this->entry), true)['mcpServers']['phel']['type']);
    }

    public function test_a_crlf_file_keeps_crlf_line_endings(): void
    {
        $original = "{\r\n  \"mcpServers\": {\r\n    \"a\": {}\r\n  }\r\n}\r\n";

        $installed = $this->editor->withEntry($original, $this->entry);

        self::assertDoesNotMatchRegularExpression("/(?<!\r)\n/", $installed, 'no bare LF');
        self::assertSame($original, $this->editor->withoutEntry($installed, false));
    }

    public function test_a_single_line_update_keeps_an_object_with_numeric_keys_an_object(): void
    {
        $updated = new JsonMcpConfigEditor('stdio')->withEntry('{"mcpServers": {"phel": {"command": "old", "env": {"0": "a"}}}}', $this->entry);

        self::assertStringContainsString('"env": {"0": "a"}', $updated);
    }

    public function test_rewriting_a_remote_entry_drops_what_made_it_remote(): void
    {
        $updated = new JsonMcpConfigEditor('stdio')->withEntry('{"mcpServers": {"phel": {"type": "http", "url": "http://x", "headers": {}, "env": {}}}}', $this->entry);

        self::assertSame(
            '{"mcpServers": {"phel": {"type": "stdio", "env": {}, "command": "./vendor/bin/phel", "args": ["mcp"]}}}',
            $updated,
        );
    }

    public function test_a_remote_entry_with_the_right_command_reads_as_outdated(): void
    {
        foreach (['"type": "http", ', '"url": "http://x", ', '"type": "sse", '] as $remote) {
            $contents = '{"mcpServers": {"phel": {' . $remote . '"command": "./vendor/bin/phel", "args": ["mcp"]}}}';

            self::assertNotEquals($this->entry, $this->editor->read($contents), $remote);
            self::assertEquals($this->entry, $this->editor->read($this->editor->withEntry($contents, $this->entry)), $remote);
        }

        self::assertEquals($this->entry, $this->editor->read('{"mcpServers": {"phel": {"type": "stdio", "command": "./vendor/bin/phel", "args": ["mcp"]}}}'));
    }

    public function test_args_written_as_an_object_are_repaired(): void
    {
        $contents = '{"mcpServers": {"phel": {"command": "./vendor/bin/phel", "args": {"0": "mcp"}}}}';

        self::assertNotEquals($this->entry, $this->editor->read($contents));
        self::assertSame(
            '{"mcpServers": {"phel": {"command": "./vendor/bin/phel", "args": ["mcp"]}}}',
            $this->editor->withEntry($contents, $this->entry),
        );
    }

    public function test_an_update_keeps_the_bytes_of_the_other_keys(): void
    {
        $original = "{\n  \"mcpServers\": {\n    \"phel\": {\n      \"command\": \"old\",\n      \"timeout\": 12345678901234567890,\n      \"ratio\": 1.0,\n      \"env\": {\"A\": \"\\u00e9\"}\n    }\n  }\n}\n";

        self::assertSame(
            "{\n  \"mcpServers\": {\n    \"phel\": {\n      \"command\": \"./vendor/bin/phel\",\n      \"timeout\": 12345678901234567890,\n      \"ratio\": 1.0,\n      \"env\": {\"A\": \"\\u00e9\"},\n      \"args\": [\"mcp\"]\n    }\n  }\n}\n",
            $this->editor->withEntry($original, $this->entry),
        );
    }

    public function test_adds_phel_after_another_server_and_removal_restores_the_bytes(): void
    {
        $original = <<<'JSON'
{
    "mcpServers": {
        "other": {"command": "npx", "args": ["-y", "other-server"]}
    },
    "zeta": 1
}

JSON;

        $installed = $this->editor->withEntry($original, $this->entry);

        self::assertSame(
            <<<'JSON'
{
    "mcpServers": {
        "other": {"command": "npx", "args": ["-y", "other-server"]},
        "phel": {
            "command": "./vendor/bin/phel",
            "args": ["mcp"]
        }
    },
    "zeta": 1
}

JSON,
            $installed,
        );
        self::assertSame($original, $this->editor->withoutEntry($installed, false));
    }

    public function test_adds_the_mcp_servers_key_when_absent_and_drops_it_again_on_request(): void
    {
        $original = "{\n\t\"other\": true\n}";

        $installed = $this->editor->withEntry($original, $this->entry);

        self::assertSame(
            "{\n\t\"other\": true,\n\t\"mcpServers\": {\n\t\t\"phel\": {\n\t\t\t\"command\": \"./vendor/bin/phel\",\n\t\t\t\"args\": [\"mcp\"]\n\t\t}\n\t}\n}",
            $installed,
        );
        self::assertSame($original, $this->editor->withoutEntry($installed, true));
        self::assertStringContainsString('"mcpServers": {}', $this->editor->withoutEntry($installed, false));
    }

    public function test_keeps_an_empty_mcp_servers_object_the_user_wrote(): void
    {
        $original = '{"mcpServers": {}}';

        $installed = $this->editor->withEntry($original, $this->entry);

        self::assertEquals(new McpServerEntry('./vendor/bin/phel', ['mcp']), $this->editor->read($installed));
        self::assertSame($original, $this->editor->withoutEntry($installed, false));
    }

    public function test_a_single_line_object_gets_a_single_line_entry(): void
    {
        $installed = $this->editor->withEntry('{"mcpServers": {"a": {"command": "a"}}}', $this->entry);

        self::assertSame(
            '{"mcpServers": {"a": {"command": "a"}, "phel": {"command": "./vendor/bin/phel", "args": ["mcp"]}}}',
            $installed,
        );
    }

    public function test_an_equal_entry_leaves_the_bytes_alone(): void
    {
        $original = "{\"mcpServers\":{\"phel\":{ \"args\":[\"mcp\"],\"command\":\"./vendor/bin/phel\" }}}\n";

        self::assertSame($original, $this->editor->withEntry($original, $this->entry));
    }

    public function test_an_outdated_entry_is_updated_and_keeps_its_other_keys(): void
    {
        $original = <<<'JSON'
{
  "mcpServers": {
    "phel": {
      "command": "phel",
      "args": ["mcp"],
      "env": {"PHEL_DIR": "/tmp/x"}
    },
    "other": {"command": "other"}
  }
}
JSON;

        $updated = $this->editor->withEntry($original, $this->entry);

        self::assertSame(
            <<<'JSON'
{
  "mcpServers": {
    "phel": {
      "command": "./vendor/bin/phel",
      "args": ["mcp"],
      "env": {"PHEL_DIR": "/tmp/x"}
    },
    "other": {"command": "other"}
  }
}
JSON,
            $updated,
        );
    }

    public function test_removing_the_first_of_several_servers_keeps_the_rest_as_written(): void
    {
        $installed = "{\n  \"mcpServers\": {\n    \"phel\": {\"command\": \"x\"},\n    \"other\": {}\n  }\n}\n";

        self::assertSame(
            "{\n  \"mcpServers\": {\n    \"other\": {}\n  }\n}\n",
            $this->editor->withoutEntry($installed, true),
        );
    }

    public function test_read_returns_null_without_a_phel_entry(): void
    {
        self::assertNull($this->editor->read(''));
        self::assertNull($this->editor->read('{"mcpServers": {"other": {}}}'));
    }

    public function test_is_empty_only_for_an_empty_object(): void
    {
        self::assertTrue($this->editor->isEmpty("{\n}\n"));
        self::assertFalse($this->editor->isEmpty('{"a": 1}'));
    }

    public function test_strings_with_braces_and_escapes_do_not_confuse_the_scanner(): void
    {
        $original = '{"note": "} \\" {", "mcpServers": {"x": {"args": ["]", "{"]}}}';

        $installed = $this->editor->withEntry($original, $this->entry);

        self::assertSame($original, $this->editor->withoutEntry($installed, false));
        self::assertSame('} " {', json_decode($installed, true)['note']);
    }

    #[DataProvider('unsupportedDocuments')]
    public function test_refuses_a_document_it_cannot_edit_safely(string $contents): void
    {
        $this->expectException(UnsupportedMcpConfigException::class);

        $this->editor->withEntry($contents, $this->entry);
    }

    public static function unsupportedDocuments(): iterable
    {
        yield 'not json' => ['{"mcpServers": {'];
        yield 'comments' => ["{\n  // note\n  \"a\": 1\n}"];
        yield 'top level array' => ['[]'];
        yield 'mcpServers is a list' => ['{"mcpServers": []}'];
        yield 'duplicate keys' => ['{"mcpServers": {}, "mcpServers": {}}'];
    }
}
