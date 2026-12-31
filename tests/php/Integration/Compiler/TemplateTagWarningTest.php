<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function realpath;
use function sprintf;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * Tags in a template had no effect in 1.0.0. A macro that compiled there with
 * the type hints of Clojure code has to compile in every 1.x.
 */
final class TemplateTagWarningTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/phel-template-tag-' . bin2hex(random_bytes(6));
        mkdir($directory);
        // macOS links its temp directory, and the warning names the real path.
        $this->directory = (string) realpath($directory);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    #[DataProvider('provideTagsWithoutAType')]
    public function test_a_tag_without_a_type_is_left_out(string $tag, string $name, string $hint): void
    {
        $run = $this->phel(sprintf("(ns app.main)\n(defmacro same [] `(fn [%s x#] x#))\n(println ((same) 3))", $tag));

        self::assertSame("3\n", $run->stdout, $run->stderr);
        self::assertSame(
            sprintf("warning: The macro at %s/main.phel:2 writes the tag ^%s, which is no type here. It is left out%s\n", $this->directory, $name, $hint),
            $run->stderr,
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideTagsWithoutAType(): iterable
    {
        yield 'a primitive of Clojure' => ['^long', 'long', ". Did you mean 'int'?"];
        yield 'its boxed class' => ['^Double', 'Double', ". Did you mean 'float'?"];
        yield 'an array of Clojure' => ['^ints', 'ints', ''];
        yield 'a class of Java' => ['^Number', 'Number', ''];
        yield 'a qualified class of Clojure' => ['^clojure.lang.IFn', 'clojure.lang.IFn', ''];
        yield 'a string' => ['^"long"', 'long', ". Did you mean 'int'?"];
        yield 'one of a union' => ['^int|long', 'long', ". Did you mean 'int'?"];
        yield 'no PHP name' => ['^my-type', 'my-type', ''];
    }

    public function test_a_type_that_is_not_loaded_yet_gives_no_warning(): void
    {
        $run = $this->phel(<<<'PHEL'
            (ns app.main (:use DateTimeImmutable :as Moment))
            (defmacro imported [] `(fn [^?Moment x# ^DateTimeInterface y# ^Object z#] x#))
            (defmacro below [] `(fn [^Below x#] x#))
            (defstruct Below [n])
            (defmacro inside [] `(do (defstruct inner [n]) (fn [^inner x#] x#)))
            (defmacro def-shape [r f] `(do (defrecord ~r [n]) (defn ~f [^Shape x#] (:n x#))))
            (def-shape Shape size)
            (println (size (->Shape 2)))
            PHEL);

        self::assertSame(["2\n", ''], [$run->stdout, $run->stderr]);
    }

    public function test_the_same_tag_outside_a_template_is_an_error(): void
    {
        $run = $this->phel("(ns app.main)\n(defmacro same [x] `(fn [~x] 1))\n(println ((same ^long y) 3))");

        self::assertSame(1, $run->exitCode);
        self::assertStringContainsString('Unable to resolve classname: long', $run->stdout . $run->stderr);
    }

    public function test_a_tag_on_the_name_of_a_function(): void
    {
        $run = $this->phel(<<<'PHEL'
            (ns app.main)
            (defmacro m [] `(defn ^long three [] 3))
            (m)
            (println (three))
            PHEL);

        self::assertSame("3\n", $run->stdout, $run->stderr);
        self::assertStringContainsString('^long', $run->stderr);
    }

    #[DataProvider('provideTypedNames')]
    public function test_a_tag_typed_on_the_name_of_a_function_keeps_its_check(string $code, string $expected): void
    {
        $run = $this->phel("(ns app.main)\n(defmacro def-same [n] `(defn ~n [x#] x#))\n" . $code);

        self::assertStringContainsString($expected, $run->stdout . $run->stderr);
        self::assertStringNotContainsString('writes the tag', $run->stderr);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideTypedNames(): iterable
    {
        $checked = '(println (try (f 3) (catch TypeError e "checked")))';

        yield 'a primitive of Clojure' => ['(defn ^long f [x] x)', "main.phel:3\n\n3| (defn ^long f [x] x)"];
        yield 'a class that PHP does not know' => ['(defn ^app.other.Thing f [x] x)' . $checked, 'checked'];
        yield 'a type further down' => ['(defn ^Later f [x] x)(defstruct Later [n])' . $checked, 'checked'];
        yield 'through a macro' => ['(def-same ^Nope f)' . $checked, 'checked'];
    }

    public function test_code_from_a_prompt(): void
    {
        $run = $this->phel('', 'eval', '(do (defmacro m [] `(fn [^Number x# ^ints y# ^my-type z#] z#)) ((m) 1 2 3))');

        self::assertSame("3\n", $run->stdout, $run->stderr);
        self::assertStringContainsString('^Number', $run->stderr);
    }

    public function test_another_use_of_the_name_makes_it_no_type(): void
    {
        $run = $this->phel(<<<'PHEL'
            (ns app.main)
            (defn List [x] x)
            (defmacro m [] `(fn [^Number x# ^List y#] #?(:clj (instance? Number x#) :phel (List x#))))
            (println ((m) 3 4) :Number)
            PHEL);

        self::assertSame("3 :Number\n", $run->stdout, $run->stderr);
    }

    /**
     * PHP knows the word and still takes it for no parameter.
     */
    public function test_a_word_of_php_that_is_no_parameter_type(): void
    {
        $run = $this->phel(<<<'PHEL'
            (ns app.main)
            (defmacro m [] `(fn [^void a# ^self b# ^static c# ^?mixed d#] [a# b# c# d#]))
            (defmacro n [] `(fn ^void [^mixed x#] x#))
            (defmacro def-types []
              `(do (defstruct Box [^static a ^callable b])
                   (definterface Runs (run [this# ^static x#]))))
            (def-types)
            (println ((m) 1 2 3 4) ((n) 1) (:a (Box 5 inc)))
            PHEL);

        self::assertSame("[1 2 3 4] 1 5\n", $run->stdout, $run->stderr);
    }

    public function test_a_plain_quote_in_a_macro(): void
    {
        $run = $this->phel("(ns app.main)\n(defmacro m [] (list 'fn '[^long x] 'x))\n(println ((m) 3))");

        self::assertSame("3\n", $run->stdout, $run->stderr);
    }

    public function test_a_type_from_another_file_is_still_checked(): void
    {
        mkdir($this->directory . '/main');
        file_put_contents($this->directory . '/main/impl.phel', '(in-ns app.main) (defstruct Shape [n])');
        $run = $this->phel(<<<'PHEL'
            (ns app.main)
            (defmacro m [] `(fn [^Shape x#] (:n x#)))
            (load "main/impl")
            (println ((m) (Shape 1)) (try ((m) [1]) (catch TypeError e "checked")))
            PHEL);

        self::assertSame(["1 checked\n", ''], [$run->stdout, $run->stderr]);
    }

    public function test_lint_and_index_keep_quiet_about_imported_types(): void
    {
        foreach (['lint', 'index'] as $command) {
            $run = $this->phel(<<<'PHEL'
                (ns app.main (:use DateTimeImmutable :as moment))
                (defmacro m [] `(fn [^moment x#] x#))
                (println (m))
                PHEL, $command);

            self::assertSame(0, $run->exitCode, $run->stdout . $run->stderr);
            self::assertStringNotContainsString('writes the tag', $run->stdout . $run->stderr);
        }
    }

    private function phel(string $source, string $command = 'run', string $argument = 'main.phel'): Subprocess
    {
        file_put_contents($this->directory . '/main.phel', $source);

        return Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 4) . '/bin/phel', $command, $argument],
            $this->directory,
            env: [...Subprocess::ownStateEnvironment(), 'PHEL_DIR' => $this->directory . '/.phel'],
        );
    }
}
