# Deliberate Divergences from Clojure

Phel follows Clojure semantics where it can. Where it does not, the difference is
a decision, and this page is the record. **If a behaviour is listed here, it is
not a bug**, except for the known gaps in section 12. Anything unlisted that differs is worth
[an issue](https://github.com/phel-lang/phel-lang/issues).

Behaviour shared with Clojure is pinned by a `:phel` reader conditional in
[phel-lang/clojure-test-suite](https://github.com/phel-lang/clojure-test-suite),
run against `main` nightly. That suite characterises Clojure JVM behaviour across
dialects; a `:phel` branch is Phel saying "here, deliberately, something else".
Host interop (section 8) has no Clojure counterpart to test against; it follows
the ADRs it links. The rows the suite has no file for are pinned by tests in this
repository, named in sections 7 and 10.

## Why they exist

Five forces produce nearly all of them:

1. **PHP has no character type.** `\a` reads as the one-character string `"a"`.
2. **PHP integers are 64-bit and promote rather than overflow.** No 32-bit `int`,
   no `ArithmeticException`, no JVM float overflow.
3. **PHP comparison is total where Java's is not.** Strings, vectors, maps and
   sets are all structurally comparable, so ordering functions return a value
   where Clojure throws.
4. **Throwing on bad input is expensive without static types,** so many
   predicates and accessors are lenient and return `nil` or `false`.
5. **PHP's own coercion leaks through the numeric casts,** which parse numeric
   strings the way PHP does.

Where Phel is lenient it usually lands where ClojureScript, Basilisp or
ClojureCLR already are; the catalogue notes it when so.

## 1. No character type

`\a`, `\space` and friends read as one-character strings.

| Function | Behaviour |
|---|---|
| `count` | `(count \a)` is `1`, not a throw |
| `ffirst`, `fnext` | seq a one-character string instead of throwing |
| `last`, `reverse` | treat a char as a one-element collection |
| `not-empty` | `(not-empty \a)` is `"a"` |
| `set` | `(set \space)` is `#{" "}` |
| `char?` | `true` for any one-character string: `(char? "0")` |
| `pr-str`, `prn-str` | print `"A"`, not `\A` (matches ClojureScript and Basilisp) |
| `string/blank?` | `(blank? \space)` is `true`: it really is whitespace |
| `int` | `(int \a)` is `0`, because `int` reads a number from a string and `"a"` holds none (matches ClojureScript). `(php/mb_ord \a)` gives the code point |

A string counts in characters: `(count "😀")` is `1`, and `subs`, `nth` and
`string/index-of` use the same positions. Clojure counts UTF-16 units and says `2`.

## 2. Numbers

| Function | Behaviour |
|---|---|
| `inc`, `dec`, `+`, `*`, `+'`, `-'`, `*'` | integer overflow promotes to BigInt; no `ArithmeticException` |
| `-` | `(-)` is `0`; Clojure throws on zero args. Integer overflow promotes to BigInt, as above |
| `int?`, `pos-int?`, `neg-int?` | `true` for a BigInt literal such as `1N` |
| `int` | 64-bit, so no 32-bit wraparound; parses numeric strings; `nil` is `0` |
| `long` | parses numeric strings, treats `nil` as `0`; still throws on `:0` / `[0]` |
| `double`, `float` | parse numeric strings (PHP float cast); `##Inf` casting is a no-op |
| `byte` | truncates toward zero *before* the range check, so `-128.000001` passes |
| `quot` | IEEE-754 rather than a throw: `(quot ##Inf 2)` is `##Inf`, `(quot ##-Inf 1)` is `##-Inf`, a NaN operand yields NaN. Division by zero still throws |
| `rem`, `mod` | IEEE-754: an infinite or NaN operand yields NaN rather than throwing. Division by zero still throws |
| `NaN?` | `(NaN? nil)` is `false` rather than a throw; a string still throws |
| `repeat` | a fractional count rounds up: `(repeat 3.14 :a)` has four elements (matches ClojureScript) |
| `/` | `(/)` is `1`, the multiplicative identity, mirroring `(*)`. Clojure throws on zero args |
| `numerator`, `denominator` | accept plain integers, treating `n` as `n/1` (matches Basilisp) |
| `bit-shift-left`, `bit-set`, `bit-test` and the other functions with a bit position | a position of 64 or more is past every bit, so `(bit-shift-left 1 64)` is `0`, and a negative one throws. Java uses the lowest six bits of the position |
| `range` | with a step of `0` and a start above the end it is empty: `(range 5 0 0)`. Clojure repeats the start forever, as both do for `(range 0 5 0)` |
| `str`, `pr-str` | a float is written in plain digits below `1.0E+17` and from `0.0001` on, and a large exponent has a plus sign: `(str 1e7)` is `"10000000.0"`, Clojure gives `"1.0E7"`. A BigInt is written without `N` |
| `parse-long` | ignores spaces around the number, as `parse-double` does in both: `(parse-long " 12 ")` is `12` |
| `format`, `printf` | take the directives of PHP's `sprintf`, plus `%n`. So `%b` writes binary, `%c` the byte of a number below 256, `nil` with `%s` is empty instead of `null`, and `%,d` is not known |
| `rename-keys` | a new name of `nil` leaves the key as it is |
| `difference`, `intersection`, `subset?` | a list or another seq counts by its elements, where Clojure throws. Both ask a map for its keys and a vector for its indexes |

`even?`, `odd?`, `neg?` and `zero?` do not validate that their argument is an
integer: floats, infinities and NaN return a boolean. `zero?` returns `false` for
non-numeric input (matches Basilisp and ClojureScript), `neg?` and `pos?` coerce
`false`/`true` to `0`/`1`, and only `nil` is rejected by `even?`, `odd?`, `neg?`
and `pos?`.

## 3. Comparison is total

Clojure throws when asked to order values that are not `Comparable`. Phel
compares them structurally.

| Function | Behaviour |
|---|---|
| `compare` | vectors, lists, map entries, eductions and seqs (`range`, `map`, `lazy-seq` results included) compare element-wise, shorter prefix first, and with each other: `(compare (range 3) [0 1 2])` is `0`. Two equal sets or maps compare `0`; unequal ones throw, as in Clojure. Comparing across *kinds* still throws, and so do transients. Two infinite seqs that agree never return, as with `=`. Numbers compare by exact value, so `(compare 9007199254740993 9007199254740992.0)` is `1` where Clojure rounds through the double and gives `0`, and NaN equals itself and sorts after every other number where Clojure gives `0` against anything. Strings compare by their UTF-8 bytes, which is code point order; Clojure compares UTF-16 code units, so a character above U+FFFF sorts differently against one from U+E000 to U+FFFF. UUIDs compare by their lowercase string, where Java's `UUID.compareTo` compares the two halves as signed numbers. Atoms, fns, vars, PHP objects and PHP arrays compare `0` when `=` and throw otherwise, so two PHP arrays with the same elements compare `0` where two Java arrays only equal themselves; two `DateTimeInterface` values compare by time |
| `sorted-map`, `sorted-set` | the default comparator is `compare`, except that a vector, list or seq key sorts after every other kind instead of throwing: `(sorted-set [1] 1)` is `#{1 [1]}`. `get`, `contains?`, `dissoc`, `disj` and `=` with a key that cannot be compared with the stored ones find nothing where Clojure throws `ClassCastException`. Inserting such a key still throws |
| `<`, `>`, `<=`, `>=` | accept any non-`nil` values and compare them with PHP's operators. Strings compare lexicographically, `(< "a" "b")` is `true`, but two numeric strings compare as numbers, so `(< "10" "9")` is `false`. Keywords and collections get an order with no meaning, `(< :a :d)` is `false`, and mixing kinds follows PHP's rules. A ratio or big number against a non-number throws, and so does `nil` |
| `min`, `max` | strings compare lexicographically; `nil` is still rejected |
| `min-key`, `max-key` | strings, vectors, maps and sets are comparable, so a value comes back instead of a throw |
| `sort-by` | a `nil`, `[]` or `{}` comparator yields an empty result instead of throwing. Other non-callable comparators, such as `5` or `:b`, throw |
| `=`, `hash` on an `eduction` | an eduction is `=` to, and hashed like, an ordered collection of its elements: `(hash (eduction (map inc) [0 1]))` is `(hash [1 2])`, so a hash map or set finds a `[1 2]` key with it, and two eductions over equal elements are `=`. Clojure hashes an eduction by identity, so its hash collections treat it as a key distinct from the vector. Each `=` or `hash` re-runs the transducer, and hashing an infinite eduction never returns. An eduction used as a key or compared more than once needs a repeatable source and transducer: a PHP generator source throws on the second pass, and a transducer such as `(map (fn [_] (rand)))` hashes differently each time |

## 4. Lenient accessors and predicates

These return `nil` or a benign value where Clojure throws.

| Function | Behaviour |
|---|---|
| `first`, `ffirst` | `nil` for a non-seqable scalar: `(first 5)` and `(first true)` are `nil`. A keyword still throws |
| `last` | `(last 0)` is `nil`. Other scalars, such as `5`, `1.5`, `true` or a keyword, throw |
| `nth` | `(nth nil _)` is `nil` for any index. A map or set is walked in its seq order, so `(nth {:a 1} 0)` is `[:a 1]` where Clojure throws. Out of bounds, an empty list included, still throws |
| `get`, `get-in` | a list or any seq is read by index: `(get '(1 2 3) 1)` is `2` and `(get-in [(map inc [1 2])] [0 1])` is `3`, where Clojure returns `nil` or the not-found value |
| `get`, `get-in` with a default | a stored `nil` counts as missing: `(get {:a nil} :a :none)` is `:none`, where Clojure gives `nil`. A keyword or a map in call position keeps the two apart as Clojure does, so `(:a {:a nil} :none)` is `nil`, and so do `find`, `contains?` and `:or` |
| `ifn?`, `indexed?` | `true` for a list, which can be called with an index: `('(1 2) 1)` is `2` |
| `reduce-kv` | a set, list, string or lazy seq is reduced with ordinal keys: `(reduce-kv f [] #{:x})` calls `(f [] 0 :x)` where Clojure throws |
| `key` | `nil` for empty or non-pair collections; the first element for sequential pairs |
| `val` | calls `next` and returns the second element; only a non-seqable scalar like `0` throws |
| `keys`, `vals` | `(keys 0)` and `(vals 0)` are `nil`, because `(empty? 0)` is `true`. Other scalars, such as `5`, `0.0` or `true`, throw |
| `contains?` | on a string, checks numeric indices only: `(contains? "abc" "a")` is `false` rather than a throw (matches ClojureScript) |
| `conj`, `conj!`, `merge` | a two-element list onto a map is a map entry: `(conj {:a 0} '(:b 1))` is `{:a 0 :b 1}` (matches Basilisp). Any other length still throws |
| `associative?` | `true` for a PHP array, and for `(seq "ab")`, which is the vector `["a" "b"]` |
| `descendants` | `nil` for a PHP class, `(descendants stdClass)` among them, rather than a throw |
| `peek` | lenient on maps (`nil`), lists, seq views, cons and lazy seqs (head), strings (last char). A seq view such as `(seq [2 3])` gives its head, `2`, where Clojure throws. Throws only for sets and non-seqable scalars |
| `walk`, `postwalk`, `prewalk` | a walker cannot tell a map entry from a two-element vector value: the entry is a plain `[k v]` vector and `map-entry?` is true for both, so `(postwalk #(if (and (vector? %) (not (map-entry? %))) (apply list %) %) {:a [1 2]})` leaves `[1 2]` alone, where Clojure returns `{:a (1 2)}` ([#4040](https://github.com/phel-lang/phel-lang/issues/4040)) |
| `empty` | a seq view, lazy seq or `Cons` gives `()` carrying the input's metadata, as a list does; Clojure gives `()` without it. A map entry gives `[]`, as a two-element vector does: `(empty (first {:a 1}))` is `[]` where Clojure returns `nil`. `seq`, `map`, `find` and `sort` over a map yield plain vectors, so `nil` only for the typed entry would depend on how the entry was obtained |
| `rest` | a map entry gives a vector, as `rest` on a vector does: `(rest (first {:a 1}))` is `[1]` where Clojure returns the seq `(1)`. So `(conj (rest e) 9)` is `[1 9]`, not `(9 1)` |
| `empty?` | `(empty? 0)` is `true` while `(seq 0)` throws, so it is not `(not (seq x))` for scalars. `(empty? 0.0)` and `(empty? 5)` are `false`; `true` and a keyword throw |
| `dissoc` | accepts a set and removes the element |
| `select-keys` | an empty string behaves as an empty associative source, yielding `{}` |
| `shuffle` | coerces any seqable; `nil` and `{}` yield `[]`, a string shuffles its characters |
| `remove` | regexes and strings are iterable, so a regex yields its pattern characters |
| `realized?` | anything not a pending delay, promise or future is "realized", including `nil` |
| `assoc`, `dissoc`, `conj` on a transient | accepted and applied, where Clojure requires `assoc!`, `dissoc!`, `conj!`. `pop` and `disj` on a transient still throw |
| `transient` | accepts a sorted map or sorted set |
| `intern` | auto-creates an unknown target namespace |
| `keyword`, `symbol` | accept symbols and keywords for the ns/name arguments, coercing to their string names. `(keyword "abc" nil)` is `nil` instead of a throw |

`(first 5)` is the case a Clojure reader hits first: Clojure throws
`Don't know how to create ISeq from: java.lang.Long`. Phel keeps `nil` through
1.x. Code that passes a scalar to `first` today reads the `nil` as "nothing
there", and turning that into a throw would break it, which the
[language stability promise](../stability.md#three-promises) rules out inside a
major. The leniency stops at the accessors in this table: `(seq 5)`, `(rest 5)` and
`(next 5)` throw, as in Clojure, so do not read a `nil` from `first` as proof that
the argument was a collection
([#3477](https://github.com/phel-lang/phel-lang/issues/3477)).

A `nil` count reads as `0` rather than throwing in `nthnext`, in the lazy arity
of `take-nth`, and in the transducer arities of `drop` and `take`, matching
ClojureScript. So `(nthnext [1 2] nil)` is `(1 2)` and `(into [] (take nil) [1 2])`
is `[]`. The collection arities of `drop` and `take` still throw, as does the
`take-nth` transducer.

`parse-boolean`, `parse-double`, `parse-long` and `parse-uuid` return `nil` for
anything they cannot parse, including non-strings, so they chain inside `when`
and `if-let` without a guard. Clojure throws on a non-string.

## 5. Stricter than Clojure

Where Phel is *less* permissive:

- `phel.string` functions require a string: `capitalize`, `lower-case`,
  `upper-case`, `starts-with?`, `ends-with?`, `includes?`, `index-of`, `replace`
  and `replace-first` throw on a non-string rather than coercing through `str`.
  This matches ClojureScript, Basilisp and ClojureCLR; the JVM's coercing
  `:default` branch is the outlier.
- `partition`, `partition-all` and their vector variants throw for a size or a
  step below 1, where Clojure returns an empty or an endless seq.

## 6. User functions can run fewer times

Results match Clojure in the first two cases below. Only the number of calls
differs, which a pure function cannot observe and one with side effects can.
The third also changes the result.

### `sort-by` calls its key function once per element

Clojure's `sort-by` builds a comparator that applies `keyfn` to both arguments,
so the key function runs twice per comparison, O(n log n) times. Phel computes
each key once, sorts `[key value]` pairs, and discards the keys. Sorting 100
elements calls the key function 100 times where Clojure calls it about 1114.

The sorted result is identical. Only the number of invocations differs, so this
is invisible to a pure key function and visible to one that counts calls, logs,
or memoises internally.

The trade was taken because the key function is user code on the hot path of a
common operation: with a key function as ordinary as `#(get % :id)` the
transform is 2.2x faster, and the gap widens with `n` because the saved calls
grow as `n log n` while the computed keys grow as `n`.

`sort` is unaffected. It applies the comparator to elements directly and there
is no key function to call.

### How many elements a lazy seq realizes is unspecified

On the JVM, a lazy seq over a vector or `range` is chunked: realizing one element
realizes its whole chunk of 32. `(take 2 (map f (vec (range 9))))` calls `f`
nine times in Clojure. Phel does not follow Clojure's chunk boundaries. `map`
over one or more collections, `filter`, `concat`, `distinct` and `reductions`
realize one element at a time, so the same form calls `f` twice
([#4007](https://github.com/phel-lang/phel-lang/issues/4007),
[#4058](https://github.com/phel-lang/phel-lang/issues/4058)). Others, such as
`keep`, `mapcat`, `take-while` and `partition-by`, realize in small batches and
may call their function a few elements ahead.

`map` over several collections advances them in order at each step and stops
at the first that ends, without advancing the ones after it. Clojure's two- and
three-collection `map` calls `seq` on every collection first, so an error in a
later collection's next element is raised there and not in Phel:
`(map vector [1] s)`, where reading the second element of `s` throws, throws in
Clojure and gives `([1 1])` in Phel.

Clojure does not promise a count, and neither does Phel: a later release may
realize more or fewer elements. Code that needs a side effect to run a set
number of times should use `doseq`, `run!` or `dotimes` instead of a lazy seq.

### A generator-backed seq that threw does not call its function again

Clojure builds `map` and `filter` on `lazy-seq`, whose body runs again on the next read after it threw, so reading the seq again calls the function again. Phel's `map`, `filter`, `concat`, `keep`, `partition` and the other seqs built on a PHP generator cannot: the generator is closed after a throw. The first read throws the error. Every later read throws a `RuntimeException` whose message names that error's class and message, without calling the function. So a function that fails once gives values on the second read in Clojure and an error on every read in Phel. The later reads do not carry the original error: keeping it would tie the seq to the error's stack trace, which leaks the seq and crashed PHP when a long one was freed. A `lazy-seq` body that threw runs again on the next read, as in Clojure ([#4057](https://github.com/phel-lang/phel-lang/issues/4057)). `lazy-cat` wraps each argument in `lazy-seq`, but the `concat` around them is generator-backed, so an argument that threw is not run again: the seq throws on every later read ([#4058](https://github.com/phel-lang/phel-lang/issues/4058)).

### Many functions return a vector instead of a seq

A function that has to realize its whole result returns it as a vector:
`sort`, `sort-by`, `reverse`, `keys`, `vals`, `take-last`, `re-seq`, `tree-seq`,
`doall`, `sequence`, and `repeat` with a count. So do `rest`, `next`, `nnext`,
`nthrest` and `cons` on a vector, and the parts that `partition`,
`partition-all` and `partition-by` give. A vector equals the seq Clojure
returns, `(= '(1 2) (sort [2 1]))` is `true`, but it differs in three ways:

- `conj` adds at the end: `(conj (sort [2 1]) 3)` is `[1 2 3]`, where Clojure
  gives `(3 1 2)`. Use `cons` to add at the front in both.
- `vector?` is `true` and `seq?` is `false`.
- It prints with square brackets.

`re-seq` without a match gives the empty vector, where Clojure gives `nil`. So
`(if (re-seq re s) ...)` always takes the true branch; write
`(if (seq (re-seq re s)) ...)`, which is right in both.

## 7. Metadata on results

Most sequence functions return a result that carries the metadata of their
first collection. Clojure returns no metadata from them. Unless a row below
says otherwise, this holds for a vector, list, set, map or lazy seq input.

| Function | Behaviour |
|---|---|
| most sequence functions, such as `map`, `filter`, `remove`, `take`, `drop`, `butlast`, `partition`, `distinct`, `reverse`, `shuffle`, `interpose`, `flatten` and `frequencies` | `(meta (map inc (with-meta [1 2] {:a 1})))` is `{:a 1}`, where Clojure returns `nil` |
| `keys`, `vals`, `subvec` | the result carries the map's or vector's metadata, where Clojure returns `nil` |
| `rest`, `next`, `nthrest`, `take-last` | on a vector, a result that drops elements carries its metadata, where Clojure returns `nil`. On a list, set, map or lazy seq it carries none, as in Clojure |
| `map`, `interleave`, `mapcat` with several collections | only the first collection's metadata is carried: `(meta (map + [1 2] v))` and `(meta (interleave [4 5 6] v))` are `nil` when only `v` has metadata. `mapcat` with two or more collections carries none, even when the first has metadata |
| `cons` | onto a list, it keeps the list's metadata and returns a list: `(meta (cons 0 (with-meta '(1) {:a 1})))` is `{:a 1}` and `(list? (cons 0 '(1)))` is `true`, where Clojure returns a `Cons` seq with no metadata |
| `next` of `cons` onto a chunked seq | a `range` or other chunked seq counts as a lazy seq, so `next` returns a new seq without its metadata: `(meta (next (cons 0 (with-meta (range 5) {:a 1}))))` is `nil`, where Clojure returns the `range` itself with `{:a 1}`. Onto a list or the seq `next` returns from a lazy seq, `next` returns that seq, metadata included, as in Clojure |
| `pop` on a subvec | popping the last element keeps the subvec's metadata: `(meta (pop (with-meta (subvec [1 2] 0 1) {:a 1})))` is `{:a 1}`, where Clojure returns `PersistentVector.EMPTY` with no metadata |
| `doall` | on a seq or list, it returns a realized vector, where Clojure returns its argument, realized. The vector keeps the input's metadata, so `(meta (doall (with-meta '(1 2) {:a 1})))` is `{:a 1}` in both languages |

Some functions carry no metadata, as in Clojure: `concat`,
`dedupe`, `partition-by`, `reductions`, `nthnext`, `cycle`, `group-by`,
`zipmap`, `vec`, `set`, `mapv` and `filterv`. For a non-empty input, `sort`
and `sort-by` keep the input's metadata in both languages. An empty result is
not covered by these rules: `(meta (take 0 v))` is `nil` while
`(meta (drop 5 v))` keeps `v`'s metadata.

These rows are pinned in this repository, in `tests/phel/core/meta.phel`:
`sequence-functions-preserve-meta`,
`sequence-functions-preserve-meta-for-every-input-kind`,
`associative-functions-preserve-meta`, `vector-only-functions-preserve-meta`,
`multi-collection-meta-comes-from-the-first`, `functions-that-carry-no-meta`,
`cons-onto-a-list-keeps-meta`, `pop-to-empty-preserves-meta` and
`doall-preserves-meta`. The `next` of `cons` row is pinned in
`tests/phel/core/cons-cell-seq-ops.phel`.

## 8. Host interop

### A string receiver is a class name

`(.m x)` reads a string `x` as a **class name**, so `(.cases "\\App\\Status")`
reaches `App\Status::cases()`. Clojure reads the same receiver as the object,
because a JVM `String` has methods and `(.length "abc")` has to work.

The host forces it: PHP strings have no methods, so `$string->m()` is never valid
PHP and there is no behaviour to preserve. Clojure's own answer for a class known
only at runtime is `clojure.lang.Reflector/invokeStaticMethod`, a function rather
than syntax ([#2881](https://github.com/phel-lang/phel-lang/issues/2881)). A
receiver the compiler can prove is an object still emits `->`, so only an
unprovable one carries the runtime test.

### A `def` may shadow a PHP class, and warns

Clojure refuses it outright:

```clojure
user=> (def RuntimeException "shadow")
Syntax error compiling def at (REPL:1:1).
Expecting var, but RuntimeException is mapped to class java.lang.RuntimeException
```

Phel accepts the `def` and warns, because the definition really does win from
there on: the bare-host-symbol fallback resolves a Phel definition before a
class, so `(new DateTime)` after `(def DateTime "shadow")` fails with
`Class "shadow" not found`. The warning names `\DateTime` as the spelling that
still reaches the class.

Warning rather than refusing is a timing decision, not a preference. Refusing is
a breaking change, and the [deprecation policy](../stability.md#deprecation-policy-for-1x)
buys one with a minor of notice first. The refusal belongs to the major that also
drops the leading `\`, because that is when a bare class name has to be
unambiguous ([#2876](https://github.com/phel-lang/phel-lang/issues/2876),
[#2827](https://github.com/phel-lang/phel-lang/issues/2827)). Until then the
leading `\` is the escape, and Clojure needs no equivalent because Java packages
are lower case while PHP's are not. The refusal is what lets the marker retire
rather than become permanent
([ADR 0015](../adr/0015-a-php-class-is-named-with-dots.md)).

### `Class/new` is not a constructor

Clojure 1.12 reads `File/new` in value position as the constructor. Phel does not:
`C/new` keeps meaning the class constant `new`.

PHP 7 lifted the ban on reserved words as member names, so `Foo::new()` is both
legal and a common named-constructor idiom, and one class can carry a constant
`new` and a static method `new` at once. Claiming the name would silently change
what existing code reads: `(League.Uri.Urn/new "urn:isbn:1234")` already calls a
real `::new()` factory, and `league/uri` and `phpbench` both ship one. Java
forbids the name outright, which is what let Clojure take it safely;
[Basilisp declined it](https://docs.basilisp.org/en/latest/differencesfromclojure.html#host-interop)
for the same reason Python does not.

A constructor as a value stays `(fn [x] (new C x))`. The two safe halves of the
Clojure 1.12 syntax are supported: `C/m` is a static method as a value, `C/.m`
an instance method as a function of its receiver
([#2883](https://github.com/phel-lang/phel-lang/issues/2883)). Where a class
carries a constant *and* a static method under one name the constant wins, as it
did before the value-position forms existed; the shadowed method stays reachable
as `(C/m x)`.

The suite does not pin this one, because no working program can observe it: a
string receiver was an error before and after, and only the message differs. It is
listed because the *capability* is a difference a Clojure reader will notice.

### A static property is read with a `$` sigil

Clojure reads a static field and a constant with one spelling, `Classname/field`,
because the JVM has no separate constant namespace. PHP has two, and a class may
carry `const slot` and `public static $slot` at once, so Phel keeps the bare name
on the constant it has always meant and spells the property `C/$prop`
([#2907](https://github.com/phel-lang/phel-lang/issues/2907)).

Assignment needs no sigil: a class constant cannot be assigned, so
`(set! C/slot v)` and `(php/oset (php/:: C slot) v)` can only mean the property
and emit `\C::$slot = v`.

The sigil is rejected anywhere it could not mean a static property, `(php/-> o $x)`
and `(php/:: C ($x))` among them. PHP would read the `$x` as one of its own
variables, which no Phel binding defines
([#2915](https://github.com/phel-lang/phel-lang/issues/2915)).

### `aset` and `set!` are macros, not functions

Clojure's `aset` is a function, so `(map (partial aset arr) …)` works. Phel's is a
**macro**, and so is `set!`.

PHP arrays are value types: a function receiving one receives a copy, so a
function `aset` would mutate the copy and drop the write. `set!` is a macro
because its first argument is a location (`(.-field o)`), not a value.

Neither can be passed to a higher-order function. Where Clojure would use
`(partial aset arr)`, wrap it: `(fn [i v] (aset arr i v))`.

### `pop` on a PHP array depends on how it is called

Clojure has no PHP arrays. Phel's `pop` is a function, so `(map pop [[1 2] [3 4]])`
is `([1] [3])`, as in Clojure. On a PHP array it behaves like PHP's `array_pop`,
and what it changes depends on the call:

- In call position, `(pop arr)` on a local removes the last element from `arr` in
  place and returns that element.
- As a value, such as `(apply pop [arr])`, it returns the last element and leaves
  `arr` unchanged, because the function receives a copy.

The suite pins both in `tests/phel/core/sequence-operation.phel`
([#4053](https://github.com/phel-lang/phel-lang/issues/4053)).

### Mutation naming: which forms got Clojure names

`set!` is the one mutating `php/*` form with a Clojure spelling
([#2884](https://github.com/phel-lang/phel-lang/issues/2884)). The rest keep the
prefix, deliberately:

| Form | Decision | Why |
|---|---|---|
| `php/oset` | `set!` in `phel.core` | Clojure spells this exact operation `(set! (.-field o) v)` |
| `php/aset`, `php/aget`, `php/aclone`, `php/alength` | core names since [#1411](https://github.com/phel-lang/phel-lang/issues/1411) | same names Clojure uses |
| `php/apush`, `php/aunset` | stay `php/*` | JVM arrays are fixed size, so Clojure has no counterpart and any core name would be invented. 1.0 freezes whatever ships, so an invented name is the expensive kind of guess |
| `php/ref`, `php/callable` | stay `php/*` | both take an **unevaluated** form, so neither can be a plain function, and both name a host mechanism with no Clojure analogue |

### Var mutation: three operations, three names

Clojure overloads `set!` across a field and a thread-local binding, and gives root
mutation its own name. Phel matches that, plus one name it inherited:

| Operation | Clojure | Phel |
|---|---|---|
| assign an object field | `(set! (.-f o) v)` | `(set! (.-f o) v)` |
| assign a static field | `(set! Foo/staticField v)` | `(set! Foo/slot v)` |
| assign the current thread-local binding | `(set! *x* v)` | `(set! *x* v)`, or `(var-set #'*x* v)` |
| change the root | `(alter-var-root #'*x* f)` | `(alter-var-root #'*x* f)` |
| *(no Clojure counterpart)* | | `(set-var *x* v)`, an internal special form writing the root directly, **rejected as source** |

`set!` on a symbol writes only the binding frame and **throws when none is
active**, so it can never change a root by accident, exactly as in Clojure.

`set-var` is the odd one out: a special form, taking a value rather than a
function, with a name that reads like Clojure's `set!` while behaving like
`alter-var-root`. A name pointing a Clojure reader at the wrong operation is the
failure mode this page exists to prevent, so it is rejected as source since
`0.52.0`, with `PHEL012` ([#2888](https://github.com/phel-lang/phel-lang/issues/2888), ADR 0018).
It remains on the closed special-form list because `binding` and `with-redefs`
expand into it internally.

```phel
(set-var *x* 3)                        (alter-var-root #'*x* (constantly 3))
```

The call shapes differ, which is why this was not a rename: `set-var` takes a
symbol and a value, `alter-var-root` a var and a function.

### `file-seq` lists each real file once

`file-seq` takes a path string and follows symlinks, as Clojure's does, but
lists each real file or directory once and never walks back into a directory
it has already entered. So a symlink to a parent directory ends the walk, on
every PHP build, where Clojure follows it until the path gets too long. The
listing leaves out the starting directory itself, which Clojure includes.
Pinned by `tests/php/Unit/Lang/Generators/FileGeneratorTest.php`
([#3537](https://github.com/phel-lang/phel-lang/issues/3537)).

### A negative index counts back from the end of a string

`phel.string/index-of` and `last-index-of` read a negative `from-index` as PHP
does: `(last-index-of "abcabc" "b" -1)` is `4`, where Clojure gives `nil`.
`trim`, `triml` and `trimr` also take away non-breaking spaces, which Clojure
keeps.

### Regex replacement strings follow PHP

With a regex match, `phel.string/replace` and `replace-first` read a string
replacement as `preg_replace` does: `$n`, `${n}` and `\n` with up to two
digits. So with one group, `"$12"` names group 12 and throws `No group 12`,
where Java reads group 1 followed by `2`. Write `"${1}2"`. Past two digits a
reference stops: `"$100"` is group 10 followed by `0`, and `"${100}"` is
literal text. `${name}` names a group as in Java, a name may contain `_`
(Java rejects it), and a named group past group 99 throws. A name that two
groups share under `(?J)` throws; under a branch reset `(?|...)` the groups
share one number, so the name works. One mix is not caught: under `(?J)`, a
branch reset beside another group of the same name, as in
`(replace "c" "/(?J)(?|(?<n>a)|(?<n>b))|(?<n>c)/" "[${n}]")`, gives `"[]"`
instead of throwing. A missing group or name throws as in Clojure, and a plain
string match replaces literally
([#4011](https://github.com/phel-lang/phel-lang/issues/4011),
[#4044](https://github.com/phel-lang/phel-lang/issues/4044)).

A `$` that starts no valid reference stays literal, as PHP reads it, where
Java throws `IllegalArgumentException`: a lone `"$"`, `"$n"`, `"${n"`, `"${}"`,
`"${1a}"` and `"${123}"`. So does a trailing backslash. `(replace "ab" #"a"
"$")` is `"$b"`.

A regex is a string here (see `Pattern objects` below), so these functions
use the shape of `match` to decide whether it is a regex. A regex starts with
`/`, has a nonempty body with each inner `/` escaped, and ends with `/` or
`/u`. Strings such as `"//"` and `"/usr/local/"` replace literally.
`"/local/"` is ambiguous and counts as a regex. Use
`(php/str_replace "/local/" "/opt/" s)` to replace that text literally
([#4026](https://github.com/phel-lang/phel-lang/issues/4026)).

Regex literals, `#regex` and bodies wrapped by `re-pattern` use the PCRE `u`
flag. The flag matches UTF-8 code points and gives shorthands such as `\w`
Unicode semantics. Use an explicit pattern string such as `"/./"` to match
bytes. `re-pattern` returns matching-delimiter strings such as `"#a#"` or
`"/a/b/"` unchanged. Both replace literally because they lack the shape
above. `#""`, `#"(?:)"`, `#regex ""`, `(re-pattern "")` and
`(re-pattern "//")` all produce the empty regex `"/(?:)/u"`.

Concatenating delimited patterns, as in `(str #"a" #"/b")`, leaves extra
delimiters inside the result. Join the pattern bodies and pass them to
`re-pattern` instead.

## 9. Calls

Clojure checks every call's argument count when the call runs. Phel checks a
call by name at compile time, and a call through a value only partly:

| Call | Too few arguments | Too many arguments |
|---|---|---|
| a known fn by name, `(f 1 2)` | `PHEL002` at compile time | `PHEL002` at compile time |
| a single-arity fn value: a local, `apply`, a higher-order fn | `PHEL401` at run time | **ignored** |
| a multi-arity fn value | throws at run time | throws at run time |

So `((fn [x] x) 1 2)` is `1`, `(apply inc 1 [17])` is `2`, and
`(update {:a 1} :a identity 2 3)` is `{:a 1}`, because `identity` drops the
extra arguments `update` passes it. Clojure throws on all three. ClojureScript
behaves like Phel.

Two reasons keep the runtime path open
([#3384](https://github.com/phel-lang/phel-lang/issues/3384),
[#3395](https://github.com/phel-lang/phel-lang/pull/3395)). Every call goes
through the fn's `__invoke`, and a count guard there costs about 6% on a trivial
body. And PHP passes callbacks more arguments than they declare by design:
`array_walk` passes the key, `set_error_handler` four values. A runtime throw
would break working interop code with no way to opt out.

A function replacement in `phel.string/replace` and `replace-first` receives
the match and each group as separate arguments: `(replace "ab" #"(a)" f)` calls
`(f "a" "a")`, where Clojure calls `(f ["a" "a"])`. Existing replacement
functions are written for that shape, so it stays. A map, set or keyword
replacement gets the single `re-groups` value, as in Clojure.

### Rest parameters

A rest parameter is always a vector, empty when no extra arguments come:
`((fn [& xs] xs))` is `[]` and `((fn [a & xs] xs) 1 2 3)` is `[2 3]`. Clojure
binds `nil` when there are no extra arguments and a seq otherwise. So
`(if xs ...)` takes the true branch in Phel even with no extra arguments; test
with `(empty? xs)` or `(seq xs)`. Kept on purpose for 1.0 ([#3957](https://github.com/phel-lang/phel-lang/issues/3957)):
code that `conj`s onto a rest vector appends at the end, and a seq would
prepend.

## 10. Reader and core macros

| Form | Behaviour |
|---|---|
| `cond` | an odd trailing form is the default: `(cond false 1 2)` is `2`. Clojure rejects an odd number of forms |
| string literals | an unknown escape keeps its backslash, as in PHP: `"a\qb"` is four characters. Clojure's reader rejects it |
| `[a &]` | a parameter vector ending in a bare `&` is accepted, where Clojure's `fn` spec requires a binding after `&`. `(fn [a &] a)` compiles and behaves as a variadic fn that binds no rest: `((fn [a &] [a]) 1 2 3)` is `[1]`, and `((fn [a &] a))` fails with `PHEL002`, "Expected: at least 1". Kept lenient on purpose ([#3524](https://github.com/phel-lang/phel-lang/issues/3524)): the form does nothing wrong at run time, so a compile error buys little against the [stability promise](../stability.md#three-promises) |
| `letfn` | a repeated name is accepted and the last definition wins everywhere, earlier bodies included: `(letfn [(f [] 1) (f [] 2)] (f))` is `2`, and in `(letfn [(f [] 1) (g [] (f)) (f [] 2)] [(f) (g)])` both calls give `2`. Phel does not reject the repeat; kept lenient for the same reason as `[a &]` ([#3524](https://github.com/phel-lang/phel-lang/issues/3524)) |
| `phel.edn/read-string` | takes options first, as Clojure does, and also the older `(read-string s opts)` order: a string first argument selects it. That order keeps returning `nil` (or `:eof`) for empty input where `(read-string {} "")` throws ([#3964](https://github.com/phel-lang/phel-lang/issues/3964)) |
| `"` inside a symbol | source code may use it, as in the struct field `say"hi`; Clojure ends the symbol at `"`. `phel.edn` follows Clojure, so `#_foo"x"` reads as `"x"` there ([#3964](https://github.com/phel-lang/phel-lang/issues/3964)) |
| `#_` and tagged literals | a discarded tagged element never runs its tag reader, so `#_ #inst "not-an-instant"` reads as nothing and a throwing `:readers` handler under `#_` is not called. Clojure reads the element, and runs its reader, before discarding it |
| syntax-quote | a symbol is qualified only once it resolves: in `(ns a)`, `` `later `` reads as `later` until `later` is defined, then as `a/later`. Clojure qualifies every unqualified symbol to the current namespace. Phel macros rely on bare template symbols, so qualifying an undefined one would change what they expand to. A form read before the definition it names keeps the bare symbol, as when `defprotocol` runs inside a form already read |
| `for` | returns a vector and walks its collections at once, where Clojure returns a lazy seq: over an endless seq it needs `:while`. Beside Clojure's pairs, `for`, `dofor` and `doseq` take a verb between binding and collection: `:in`, `:range`, `:keys` or `:pairs`. `(for [x :in m] x)` gives the values of a map, `(for [x m] x)` its entries |

The suite has no file for `cond`, `for` or the string reader, so these rows are
pinned in this repository instead: `tests/phel/core/control-structures.phel`
(`cond`), `tests/phel/reader.phel` (string escapes) and
`tests/phel/core/for-loop.phel` (`for`).

## 11. Absent concepts

| Clojure | Phel |
|---|---|
| `aclone`, `vec` aliasing an array, reference identity | PHP arrays are value types; nothing to alias ([#1735](https://github.com/phel-lang/phel-lang/issues/1735)) |
| `special-symbol?` | Phel does not recognise the JVM special-symbol set |
| Class objects (`string?` on a class) | classes are represented as strings |
| refs and agents | not implemented: `ref` and `agent` do not resolve, so `add-watch` takes an atom or a var |
| Pattern objects | a regex literal is a PHP pattern string, so `(= #"a" #"a")` is `true` (matches Basilisp) and `string?` is true for it. Which string a literal compiles to is not promised. `phel.string/replace` reads a string as a regex when it has the slash-delimited shape described above (see "Regex replacement strings follow PHP"). It gets a type of its own in 2.0 ([ADR 0025](../adr/0025-a-regex-is-a-string-until-2.0.md)) |
| `deftype` and `defrecord` names as class objects | the name is the positional constructor fn, so `(Point 1 2)` builds one, as every `defstruct` user relies on. In a class position it reads as the class: `new`, `instance?`, `catch`, `extend-type`, a tag such as `^Point p` and the parent of a `defexception` take it, also as `shapes/Point`. As a value it stays the fn ([#3959](https://github.com/phel-lang/phel-lang/issues/3959)) |
| record extension map | a record holds only its fields. `(assoc r :z 1)` throws `InvalidArgumentException` and `(map->R {:a 1 :z 2})` ignores `:z`; Clojure keeps the extra key in the record's extension map. `map->R` keeps ignoring it because code passes wider maps, such as database rows. For the same reason `phel.walk` turns a struct into a hash map when a walker returns a key that is not a field: `(postwalk-replace {:x :z} (point 1 2))` is the hash map `{:x 1 :y 2 :z 1}`, where Clojure returns a record with `:z` in its extension map ([#3959](https://github.com/phel-lang/phel-lang/issues/3959) [#4040](https://github.com/phel-lang/phel-lang/issues/4040)) |
| `:extend-via-metadata` order | a metadata implementation wins over every other one. Clojure tries an inline `deftype`/`reify` method first; Phel registers inline methods the same way as `extend-type`, so it cannot tell them apart ([#3959](https://github.com/phel-lang/phel-lang/issues/3959)) |
| Unbound vars | `declare` and `(def x)` bind `nil`, so `(bound? #'x)` is `true` and a later `(defonce x v)` keeps `nil`. Write `(def x v)` after a `declare`. A declared name keeps its value when the namespace loads again, which is what `defonce` relies on, and telling "declared" from "defined as nil" would need a var state the registry does not have ([#3961](https://github.com/phel-lang/phel-lang/issues/3961)) |

## 12. Known gaps, not decisions

`case` returns `nil` when nothing matches and there is no default clause; Clojure
throws. The suite marks it `:phel` with a note that it is arguably a real semantic
gap.

The suite also pins these with a `:phel` branch, but they are bugs, each with an
open issue. Expect them to change:

| Clojure | Phel today |
|---|---|
| `(set {:a 1 :b 2})` is `#{[:a 1] [:b 2]}` | `#{1 2}`: `set` collects a map's values ([#3556](https://github.com/phel-lang/phel-lang/issues/3556)) |
| `(repeatedly 1/2 +)` is `(0)` | a ratio count throws a `TypeError` in `repeat` and `repeatedly` ([#3557](https://github.com/phel-lang/phel-lang/issues/3557)) |

## Keeping this page honest

The suite is the source of truth. To re-derive the list:

```bash
git clone --depth 1 https://github.com/phel-lang/clojure-test-suite
grep -rn -B4 ':phel' clojure-test-suite/test --include='*.cljc'
```

Each `:phel` branch carries a comment explaining the divergence. A new one absent
from this page means the page is stale.
