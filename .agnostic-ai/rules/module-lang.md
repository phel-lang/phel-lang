---
name: module-lang
description: 'Load when changing Lang: runtime types, persistent collections, transients, registry or language primitives.'
scope: src/php/Lang
---

# Lang Module

Runtime types, persistent collections and language primitives. A leaf with no Gacela pattern: other modules use its types directly. It depends only on `Phel\Shared` (`AbstractType::__toString()` uses `Printer::readable()`; `AbstractPersistentStruct` encodes keys with `Munge`, in lockstep with the compiler).

## Do not rename

Generated PHP and cached artifacts call these FQNs: `Registry::readRoot` (`GlobalVarEmitter`), `GetIn` (`GetInCallEmitter`), `AssocIn` (`AssocInCallEmitter`), `Destructure` (`VectorBindingDeconstructor`), `LoadClasspath` (`LoadEmitter`), `ReferenceCheck` (`AtomMethodCallEmitter`), `AbstractPersistentStruct::setMutableField` (the `set!` expansion for a mutable `deftype` field; `DefStructEmitter` emits `MUTABLE_KEYS`). `LoadClasspath` lives here, not in Compiler, because its state is the `phel.core/*load-classpath*` slot in `Registry`.

## Boundaries

- `\Phel` (`src/Phel.php`, not Lang) is the root facade over `Registry`, used by Api and Interop. Lang must NOT call it (leaf to root cycle); use `Registry` or `TypeFactory`.
- `Registry`, `TypeFactory` and `PhelVarStateRegistry` are singletons: use `getInstance()`.
- `Registry` keys are dot-separated after the `-` to `_` munge (`phel.core`, `my_app.lib`); the compiler feeds them through `Munge::encodeRegistryKey`. `Symbol::getFullName` returns dot form, except a namespace that is a PHP class FQN (leading `\`) keeps the backslash for static-method shorthand.
- `Registry::readRoot(ns, name)` is the one-hop read compiled code uses for a var that is not `^:dynamic`/`^:redef`. `\Phel::getDefinition()` reads the same array behind a dynamic-scope gate that only a `^:dynamic` var trips. `DynamicScope::hasBoundName()` is the cheap gate before the fiber-local `hasBinding` lookup.
- `PhelType::nameOf()` mirrors `phel.core/type`. PHP code naming a type for a user reads it here, never `get_debug_type()` (it names the implementation; a map's name changes at eight entries). Branch order matches `predicates.phel`; `tests/phel/core/phel-type-parity.phel` pins it.

## Values

- `BigInt`, `Ratio`, `BigDecimal`, `UUID` and `PhpClass` are `final readonly` with no I/O or static state. `BigInt` owns sign and metadata; the sign-agnostic digit kernels live in `BigIntMagnitude`. `Ratio` is always normalized and `create()` collapses to `int`/`BigInt` when integral. `BigDecimal` is equal by `compareTo` (1.20M = 1.2M), and its `__toString` omits `M` (the REPL appends it).
- `NumericOperations` owns the contagion ladders and `compareExact`, the exact order of `compare` and sorted collections (NaN last). `compare` and `isEqual` stay float-contagious for `<`, `>` and `==`. Lifting is in `NumericCoercion` (`toExactRational` takes a float's binary value, never its shortest decimal), and `IntegerOverflow` promotes int ops to `BigInt`.
- `Keyword::create(string)` splits on the first `/` like `Symbol::create`; `createForNamespace` is verbatim.
- `Atom` compares by identity, never by dereferenced value.
- `MetaInterface::withMeta()` always returns a copy, except `Keyword::withMeta()`, which always throws (keywords carry no metadata, as in Clojure). Every other concrete implementation carries `#[NoDiscard]`: PHP does not inherit it from the interface (`tests/php/Unit/Lang/Collections/NoDiscardTest.php`). `CopyLocationFromTrait` leaves `setStartLocation`/`setEndLocation` abstract so each type keeps its copy-vs-mutate strategy.

## Vars

- `PhelVar` is a `readonly` handle to a global `def`. `withMeta` returns a handle-local copy; `meta()` and mutators address canonical per-var state.
- That state (watches, metadata, dynamic-flag cache) lives in `PhelVarStateRegistry`, keyed by `(ns, name)`. On a metadata change (`alter-meta!`, `reset-meta!`, re-`def`) call `invalidateDynamicCache(ns, name)` there, NOT in `PhelVar`.

## Lazy values

- `LazySeq` caches the raw thunk result (`$realized` is `mixed`). Private `realizeSeq()` is the one narrowing point; it throws `NotASeqException` for a non-seq body like `(lazy-seq 5)`. A `nil` body is the empty seq.
- `LazySeq::realize()` keeps a thunk until it returns: a thunk that threw, or whose fiber was dropped (hence `finally`, not `catch`), runs again on the next read, as in Clojure. While it runs, `$fn` holds the cell itself, so a read from inside its own body throws `LogicException` instead of reading as empty. A generator thunk (`fromGenerator`, `tailOf`) cannot run again: it hands its error to `realize()` through a static, and the cell keeps a thunk that throws a `RuntimeException` naming that error. `ChunkedSeq` and `MemoizedThunk` keep the same text. Never keep the error itself, nor set it as `previous`: its trace holds the seq's head, a cycle that leaks the chain and that the collector frees recursively (a crash at about 60,000 elements), and PHP appends an error in flight to the end of a `previous` chain, which would change the user's error. A generator that ended without returning was closed by a dropped fiber; `endOf()` turns that into an error instead of an end of seq.
- Releasing a chain must not recurse per link: PHP frees nested objects with no stack guard. `LazySeq` and `MemoizedThunk` have an `@internal` `__destruct`: a pseudo-random one call in 32 (a full-period generator, at most 364 calls of one class between cuts; a seq of seqs runs longer on its spine, at most 3,850 links at 768 calls per link, about 2.6 times below a crash in a default-stack fiber) queues its link in a private static queue, and the outermost one per stack (main or fiber) drains it in a loop after detaching its own properties. Never a fixed period: it locks onto seqs of seqs and misses the spine. A depth count cannot work: the engine frees properties after `__destruct` returns. Detach only on a real free. Once shutdown functions start (a flag set by one registered on first use, never from inside another: an `exit()` in an earlier one would skip it and the destructor pass would empty live seqs), every call keeps its link in the queue without detaching, as the destructor pass reaches live objects, and clears `$settled`, so the next constructor drops the kept links and a seq streamed in a shutdown function is still freed as it goes. A second flag marks PHP's destructor pass, set by a shutdown function registered from the first that registers itself again while links are still kept, so it runs after nested shutdown functions too: from then on no constructor drains, as kept links can hang off objects whose destructors already ran. While the cycle collector runs (`gc_status()['running']`) nothing is cut, so a long cyclic chain recurses as before; keeping links there only delays the collection, as the collector frees what it already destructed recursively. Links a dropped fiber left queued also clear `$settled`; the hot constructor path checks only that flag. A drain only drops queue references and never detaches, so it is safe during shutdown. Drain errors go through `Collections\ReleaseErrors::chain()` (`@internal`, shared with `ReleaseAnchorList`): throw the first, append the new links of each later chain to its end. An error from a drain a constructor ran waits in a static for the next release. Keep the fast path inline and the link properties non-readonly; never unlink a chain from its head (tails are shared). No destructor on `Cons` or `ChunkedSeq` (walk cost); an unread `ChunkedSeq`'s generator chain still frees recursively (#4033). Links released during a drain wait for it, so streaming a long seq inside a destructor holds memory. `tests/php/Unit/Lang/Collections/LazySeq/LazySeqReleaseTest.php` pins it.
- `Eduction` re-runs its chain on every consumption, so it has no size. It is sequential: `equals()` and `hash()` treat it as an ordered collection of its elements and re-run the chain each time (Clojure hashes it by identity). `empty?`/`first` pull one element (`Seq::isEmpty`, `Seq::first`); `count` refuses with an actionable message.

## Compiled-path helpers

These answer exactly as the core fns they replace.

- `GetIn::path(ds, keys, notFound)`: maps and vectors inline, other `coll?`/array/string levels via registry `phel.core/get`; a transient or scalar level gives `notFound`.
- `AssocIn::path` / `AssocIn::update`: runtime's `get` down, `assoc` up order; a missing or nil level becomes `{}`. Maps and `int`-indexed vectors inline, other levels via registry `get`/`assoc`.
- `ReferenceCheck::requireMethod(x, method, fnName)`: returns `x` when it has `method`, else throws `InvalidArgumentException` naming `fnName` and the Phel type, as `deref` and `reset!` do.
- `Destructure::nthNext(v, n)`: exactly `n` `cdr()` calls, so the tail keeps its `SubVector`, metadata and `nil` when exhausted.

## Collections

- `ValueIdentity::isSame()` is the unchanged-value test behind keyed writes that return the receiver (map `put`, vector `update`, struct `put`). It is identity with signed zero counted as a change, never `=`: an equal but distinguishable value (`-0.0`, a `BigInt`, a vector with other metadata) must still be written. A PHP array is never "same": `===` walks arrays, throws on recursive ones and misses references. An inline `===` before the call must check `is_array` first.
- The natural order of sorted maps and sets (`SortedArrayHelper::defaultCompare`) is `phel.core/compare`: two kinds without an order throw, `nil` sorts first, and only a sequential key sorts after every other kind (#4111). Change both together; `tests/phel/core/sorted-collections.phel` checks they agree. Reads (`contains`, `find`, `remove`) go through `SortedArrayHelper::lookup`, which reads an incomparable key as absent under the natural order, so `=` and `get` never throw.
- Sequential equality has one rule, in `Collections\SequentialEquality`: a vector, list, lazy or chunked seq, `Cons`, queue, map entry or `Eduction` equals any other of them with `=` elements in order; nothing else (sets, maps, structs, PHP arrays, nil) equals one. Every sequential `equals()` gates on `isSequential()` and compares in order (lists and the vector-vector and entry-vector paths keep their own fast walks), so `=` is symmetric whichever side dispatches. Its size reject trusts only O(1)-counted types, never `instanceof Countable`: `LazySeq`, `ChunkedSeq` and `Cons` are Countable and realize every element, which hangs on an infinite seq.
- `TransientStateTrait` (`persistent()` invalidates; mutators and reads call `ensureTransientActive()`) sits on the object Phel code holds: `TransientVector`, `TransientMapWrapper` (returned by every `PersistentMap*::asTransient()`) and, redundantly, `TransientSortedMap`. Sets inherit it from their wrapper. Never add it to `TransientHashMap`/`TransientArrayMap`: user code never reaches them, and `TransientArrayMap::put()` must hand its contents to a fresh `TransientHashMap` on overflow. `tests/phel/core/transient-safety.phel` pins reuse-after-`persistent!`, reads included, for all six flavors.
- A transient keeps its source's metadata and returns it on `persistent()` (`TransientMetaRoundTripTest`); `TransientArrayMap` copies it into the `TransientHashMap` it promotes to. Transients built from scratch have none. Map `merge`, vector/set `concat` and the compiler's `assoc`/`conj` specialization rely on this.
- Every transient is callable like its persistent counterpart (`__invoke` on the concrete class, not the interface).
- Sets share `HashSet\AbstractTransientSet` and `HashSet\AbstractPersistentSet`, both delegating to a map keyed by member.
- Choose the `merge()` strategy by trait, never by `instanceof` in the base. `AbstractPersistentMap::merge()` folds with `put()` (returns `$this` on an empty `$other`) for `PersistentSortedMap` and `AbstractPersistentStruct`; `PersistentHashMap`/`PersistentArrayMap` use `Map\TransientMergeStrategyTrait` (bulk build, always a fresh instance). Both keep the receiver's meta (`PersistentMapMergeTest`).
