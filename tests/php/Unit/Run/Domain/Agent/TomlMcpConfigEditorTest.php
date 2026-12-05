<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Domain\Agent;

use Phel\Run\Domain\Agent\McpServerEntry;
use Phel\Run\Domain\Agent\TomlMcpConfigEditor;
use Phel\Run\Domain\Agent\UnsupportedMcpConfigException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TomlMcpConfigEditorTest extends TestCase
{
    private TomlMcpConfigEditor $editor;

    private McpServerEntry $entry;

    protected function setUp(): void
    {
        $this->editor = new TomlMcpConfigEditor();
        $this->entry = new McpServerEntry('./vendor/bin/phel', ['mcp']);
    }

    public function test_new_file_holds_only_the_phel_table(): void
    {
        self::assertSame(
            "[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n",
            $this->editor->withEntry('', $this->entry),
        );
    }

    public function test_appends_the_table_after_other_tables_and_removal_restores_the_bytes(): void
    {
        $original = <<<'TOML'
model = "gpt-5"

[mcp_servers.context7]
command = "npx"
args = ["-y", "@upstash/context7-mcp"]

[mcp_servers.context7.env]
MY_ENV_VAR = "x"

TOML;

        $installed = $this->editor->withEntry($original, $this->entry);

        self::assertSame(
            $original . "\n[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n",
            $installed,
        );
        self::assertSame($installed, $this->editor->withEntry($installed, $this->entry));
        self::assertSame($original, $this->editor->withoutEntry($installed, true));
    }

    public function test_a_file_without_a_final_newline_gets_one_before_the_table(): void
    {
        self::assertSame(
            "a = 1\n\n[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n",
            $this->editor->withEntry('a = 1', $this->entry),
        );
    }

    public function test_replaces_only_command_and_args_inside_an_existing_table(): void
    {
        $original = <<<'TOML'
[mcp_servers.phel]
# started by agent-install
command = 'phel'
args = [
  "mcp",
]
startup_timeout_sec = 20

[mcp_servers.phel.env]
PHEL_DIR = "/tmp/phel"

[other]
x = 1

TOML;

        self::assertSame(
            <<<'TOML'
[mcp_servers.phel]
# started by agent-install
command = "./vendor/bin/phel"
args = ["mcp"]
startup_timeout_sec = 20

[mcp_servers.phel.env]
PHEL_DIR = "/tmp/phel"

[other]
x = 1

TOML,
            $this->editor->withEntry($original, $this->entry),
        );
    }

    public function test_an_equal_entry_written_another_way_is_left_alone(): void
    {
        $original = "[ mcp_servers . \"phel\" ] # ours\nargs = [ 'mcp' ]\ncommand = \"./vendor/bin/phel\"\r\n";

        self::assertSame($original, $this->editor->withEntry($original, $this->entry));
        self::assertEquals($this->entry, $this->editor->read($original));
    }

    public function test_adds_missing_keys_under_the_header(): void
    {
        self::assertSame(
            "[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\nenabled = true\n",
            $this->editor->withEntry("[mcp_servers.phel]\nenabled = true\n", $this->entry),
        );
    }

    #[DataProvider('tablesMissingAKey')]
    public function test_a_table_missing_one_key_gets_it_once(string $original, string $expected): void
    {
        $installed = $this->editor->withEntry($original, $this->entry);

        self::assertSame($expected, $installed);
        self::assertEquals($this->entry, $this->editor->read($installed));
        self::assertSame($installed, $this->editor->withEntry($installed, $this->entry), 'a second run changes nothing');
    }

    public static function tablesMissingAKey(): iterable
    {
        yield 'command only' => [
            "[mcp_servers.phel]\ncommand = \"old\"\n",
            "[mcp_servers.phel]\nargs = [\"mcp\"]\ncommand = \"./vendor/bin/phel\"\n",
        ];
        yield 'args only' => [
            "[mcp_servers.phel]\nargs = [\"old\"]\n",
            "[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n",
        ];
        yield 'command only, then another table' => [
            "[mcp_servers.phel]\ncommand = \"old\"\n\n[other]\nx = 1\n",
            "[mcp_servers.phel]\nargs = [\"mcp\"]\ncommand = \"./vendor/bin/phel\"\n\n[other]\nx = 1\n",
        ];
    }

    public function test_a_remote_server_is_rewritten_as_a_stdio_one(): void
    {
        $original = "[mcp_servers.phel]\nurl = \"http://localhost:1\"\nbearer_token_env_var = \"T\"\nstartup_timeout_sec = 5\n";

        self::assertEquals(new McpServerEntry('', []), $this->editor->read($original), 'a url reads as outdated');
        self::assertSame(
            "[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\nstartup_timeout_sec = 5\n",
            $this->editor->withEntry($original, $this->entry),
        );
    }

    public function test_a_quoted_table_name_with_an_equals_sign_is_still_a_table(): void
    {
        $other = "[mcp_servers.\"a=b\"]\ncommand = \"keepme\"\n";
        $original = "[mcp_servers.phel]\nurl = \"https://x\"\n\n" . $other;

        $installed = $this->editor->withEntry($original, $this->entry);
        self::assertSame("[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n\n" . $other, $installed);

        $withKeyEqVal = "[mcp_servers.phel]\ncommand = \"x\"\n\n[mcp_servers.\"key=val\"]\ncommand = \"keepme\"\n";
        self::assertSame("[mcp_servers.\"key=val\"]\ncommand = \"keepme\"\n", $this->editor->withoutEntry($withKeyEqVal, false));
    }

    public function test_dotted_remote_keys_are_dropped_too(): void
    {
        $original = "[mcp_servers.phel]\nurl = \"https://x\"\nhttp_headers.X = \"y\"\nenv_http_headers.T = \"TOK\"\nstartup_timeout_sec = 5\n";

        self::assertSame(
            "[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\nstartup_timeout_sec = 5\n",
            $this->editor->withEntry($original, $this->entry),
        );
        self::assertEquals(
            new McpServerEntry('', []),
            $this->editor->read("[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\nhttp_headers.X = \"y\"\n"),
        );
    }

    public function test_a_quoted_key_with_a_hash_skips_its_multiline_value(): void
    {
        $original = "[mcp_servers.phel]\n\"a#b\" = \"\"\"\ncommand = \"inside\"\n\"\"\"\ncommand = \"old\"\nargs = [\"mcp\"]\n";

        self::assertSame(
            "[mcp_servers.phel]\n\"a#b\" = \"\"\"\ncommand = \"inside\"\n\"\"\"\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n",
            $this->editor->withEntry($original, $this->entry),
        );
    }

    public function test_a_byte_order_mark_is_kept_and_does_not_hide_the_first_line(): void
    {
        $bom = "\xEF\xBB\xBF";
        $original = $bom . "[mcp_servers.phel]\ncommand = \"old\"\nargs = [\"mcp\"]\n";

        $installed = $this->editor->withEntry($original, $this->entry);

        self::assertSame($bom . "[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n", $installed);
        self::assertEquals($this->entry, $this->editor->read($installed));
        self::assertSame($bom, $this->editor->withoutEntry($installed, false));
        self::assertTrue($this->editor->isEmpty($bom . "\n"));
    }

    public function test_a_multiline_inline_table_is_one_value(): void
    {
        $original = "[mcp_servers.phel]\nenv = {\n  command = \"inner\",\n  url = \"keep\",\n  X = \"1\"\n}\ncommand = \"old\"\nargs = [\"mcp\"]\n";

        self::assertSame(
            "[mcp_servers.phel]\nenv = {\n  command = \"inner\",\n  url = \"keep\",\n  X = \"1\"\n}\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n",
            $this->editor->withEntry($original, $this->entry),
        );
    }

    #[DataProvider('unreadableArgs')]
    public function test_args_it_cannot_read_exactly_read_as_outdated(string $args): void
    {
        $contents = "[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = " . $args . "\n";

        self::assertNotEquals($this->entry, $this->editor->read($contents));
        self::assertEquals($this->entry, $this->editor->read($this->editor->withEntry($contents, $this->entry)));
    }

    public static function unreadableArgs(): iterable
    {
        yield 'a closing bracket in a trailing comment' => ['[] # ["mcp"]'];
        yield 'a number' => ['["mcp", 1]'];
        yield 'an inline table' => ['["mcp", { a = 1 }]'];
    }

    public function test_args_with_comments_and_a_trailing_comma_read(): void
    {
        self::assertEquals(
            $this->entry,
            $this->editor->read("[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [ # why\n  'mcp', # the subcommand\n] # done\n"),
        );
    }

    public function test_brackets_and_quotes_inside_multiline_strings_do_not_open_an_array(): void
    {
        foreach (["notes = '''it's [todo'''\nmodel = \"x\"\n", "x = [\"\"\"\n[[\n\"\"\"]\nmodel = \"x\"\n"] as $original) {
            $installed = $this->editor->withEntry($original, $this->entry);

            self::assertSame($installed, $this->editor->withEntry($installed, $this->entry), 'no second table');
            self::assertSame($original, $this->editor->withoutEntry($installed, false));
        }
    }

    public function test_a_header_on_the_last_line_without_a_line_break_gets_one(): void
    {
        self::assertSame(
            "[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n",
            $this->editor->withEntry('[mcp_servers.phel]', $this->entry),
        );
    }

    public function test_another_keys_multiline_string_is_skipped_inside_the_table(): void
    {
        $original = "[mcp_servers.phel]\nnote = \"\"\"\ncommand = \"fake\"\n\"\"\"\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n";

        self::assertSame($original, $this->editor->withEntry($original, $this->entry));
    }

    public function test_removal_in_the_middle_keeps_neighbours_and_their_comments(): void
    {
        $installed = <<<'TOML'
[a]
x = 1

[mcp_servers.phel]
command = "./vendor/bin/phel"
args = ["mcp"]

[mcp_servers.phel.env]
K = "v"

# the b table
[b]
y = 2

TOML;

        self::assertSame(
            "[a]\nx = 1\n\n# the b table\n[b]\ny = 2\n",
            $this->editor->withoutEntry($installed, true),
        );
    }

    public function test_header_like_text_inside_a_multiline_string_is_not_a_table(): void
    {
        $original = "note = \"\"\"\n[mcp_servers.phel]\n\"\"\"\n";

        self::assertNull($this->editor->read($original));
        self::assertSame(
            $original . "\n[mcp_servers.phel]\ncommand = \"./vendor/bin/phel\"\nargs = [\"mcp\"]\n",
            $this->editor->withEntry($original, $this->entry),
        );
    }

    public function test_is_empty_only_for_blank_text(): void
    {
        self::assertTrue($this->editor->isEmpty("\n\n"));
        self::assertFalse($this->editor->isEmpty("# kept\n"));
    }

    #[DataProvider('unrecognizedEntries')]
    public function test_refuses_a_phel_entry_in_a_form_it_does_not_recognize(string $contents): void
    {
        $this->expectException(UnsupportedMcpConfigException::class);

        $this->editor->withEntry($contents, $this->entry);
    }

    public static function unrecognizedEntries(): iterable
    {
        yield 'inline table in [mcp_servers]' => ["[mcp_servers]\nphel = { command = \"phel\" }\n"];
        yield 'dotted keys at the root' => ["mcp_servers.phel.command = \"phel\"\n"];
        yield 'inline map at the root' => ["mcp_servers = { phel = { command = \"phel\" } }\n"];
        yield 'inline table in [mcp_servers] after a BOM' => ["\xEF\xBB\xBF[mcp_servers]\nphel = { command = \"phel\" }\n"];
        yield 'unclosed inline table' => ["[mcp_servers.phel]\nenv = {\n  X = \"1\"\n"];
        yield 'array of tables' => ["[[mcp_servers.phel]]\ncommand = \"phel\"\n"];
        yield 'table twice' => ["[mcp_servers.phel]\n[mcp_servers.phel]\n"];
        yield 'multi-line command' => ["[mcp_servers.phel]\ncommand = \"\"\"\nphp\"\"\"\nargs = [\"mcp\"]\n"];
        yield 'subtable without its table' => ["[mcp_servers.phel.env]\nFOO = \"bar\"\n"];
        yield 'inline mcp_servers without phel' => ["mcp_servers = { ctx = { command = \"npx\" } }\n"];
        yield 'unreadable table header' => ["[mcp_servers.phel\ncommand = \"x\"\n"];
        yield 'unclosed array' => ["x = [\n\"a\",\n"];
        yield 'unclosed multi-line string' => ["x = \"\"\"\nabc\n"];
        yield 'remote-only subtable' => ["[mcp_servers.phel]\nurl = \"http://x\"\n[mcp_servers.phel.http_headers]\nA = \"b\"\n"];
    }
}
