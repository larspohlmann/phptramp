# Subject Delegation Scoring Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Classify every scoring hop as *ride-along* or *subject*; judge
`--limit`/`--warn-limit` on ride-along hops and a new `--subject-limit` on total
hops, so layered parse/transform chains are reported only once they are long.

**Architecture:** The index records, per forward site, whether the callee's
result is kept; `ParamInfo` derives "subject" from that plus parameter position.
`ChainTraversal` stamps each `Hop`, `Finding` carries the subject count,
`Thresholds` decides severity from both counts, and reporters render the split.

**Tech Stack:** PHP ≥ 8.2, nikic/php-parser ^5, PHPUnit, PHPStan max, PHPCS
PSR-12, PHPMD codesize, Infection (diff-scoped, minMsi 80).

**Spec:** `docs/superpowers/specs/2026-12-14-subject-delegation-design.md`
(approved 2026-12-14). Read it before Task 1; this plan does not repeat its
rationale.

## Global Constraints

- GitHub issue #29 goes in the branch
  (`feature/29-subject-delegation`, via `git flow feature start`, off
  `develop`) and every commit type: `feat(#29): …`, `test(#29): …`,
  `docs(#29): …`. One task per commit.
- `composer check` green before every commit; `composer infection:diff` (after
  `git fetch origin main`) green before the PR. Escaped mutants get a test.
- Clean Code rules in CLAUDE.md apply: `final` + `readonly`, no boolean flag
  parameters, guard clauses, every touched `src/` file PHPMD-clean.
- No new production dependency.
- Subject hop = forwarded param at **position 0** (variadic included) **and
  every** forward site keeps the callee's result. Kept = the call is not the
  direct child of a `Stmt\Expression`, and no ancestor up to the enclosing
  statement is an `Expr\Throw_`.
- `parent::` delegator hops (`viaParent`) count in neither tally and carry no
  kind.
- Default `subjectLimit` when unset: `max(8, bar + 1)`, bar = `warnLimit` if
  enabled, else `limit` if enabled (> 0), else none (→ 8). Explicit positive
  `subjectLimit` ≤ bar → `InvalidArgsException`. `0` disables.
- Subject tier yields **warning** only; most severe tier wins; `minClasses`
  gates every tier.
- Headline with subject hops:
  `$postUrl: 3 pass-through hops (1 ride-along, 2 subject) across 2 classes`.
  Without subject hops: byte-identical to today.
- JSON: top level always gains `subjectLimit` (effective value, `null` when
  0/off) after `warnLimit`; per finding `rideAlongHops` + `subjectHops`, per
  scoring node `"kind": "ride-along"|"subject"` — **only** on findings with
  `subjectHops > 0`.

## Review Focus

1. A pre-upgrade config with `warnLimit: 9` and no `subjectLimit` must load and
   run without an exception (effective subject limit 10) — Task 3.
2. `limit 10, warnLimit 0`, no `subjectLimit`: an 8-hop pure ride-along chain
   must not warn (effective subject limit 11) — Task 3.
3. A cache written by the previous version must be a miss, never a stale
   `ForwardSite` without the new field — Task 1 (format bump + test).
4. An existing baseline must still match a chain that has become partly
   subject (fingerprints exclude counts) — Task 5 fixture `mixed-chain`
   with a baseline round-trip assertion in `BaselineFilterTest`.
5. `--changed-only` JSON of a subject chain carries both `changed` and `kind`
   on each node, in that key order — Task 4 `JsonReporterTest`.

---

### Task 1: Record "result kept" per forward and derive the subject param

**Files:**
- Modify: `src/Index/ForwardSite.php`, `src/Index/ForwardCollector.php`,
  `src/Index/ParamInfo.php`, `src/Cache/FileIndexCache.php` (`FORMAT` 3 → 4)
- Test: `tests/Index/UsageClassifierTest.php`, `tests/Cache/FileIndexCacheTest.php`

**Interfaces:**
- Produces: `ForwardSite::__construct(CalleeRef $callee, int|string $argKey, int $line, bool $keepsResult)`
  — `keepsResult` is data on a value object (allowed by CLAUDE.md).
- Produces: `ParamInfo::delegatesAsSubject(): bool` — true iff
  `position === 0 && forwards !== [] && every forward->keepsResult`.

- [ ] **Step 1: Write the failing tests** in `UsageClassifierTest` (use the
  existing `classify($body, $params)` helper; assert on
  `['p']->delegatesAsSubject()` and, where useful, `forwards[0]->keepsResult`):
  - `testReturnedForwardIsSubject`: `return other($p);` → true
  - `testAssignedForwardIsSubject`: `$x = other($p); return $x;` → true
  - `testForwardAsArgumentIsSubject`: `return wrap(other($p));` → true
  - `testForwardInsideNewIsSubject`: `return new Box(other($p));` → true
  - `testMethodChainOnForwardIsSubject`: `return other($p)->go();` → true
  - `testBareStatementForwardIsNotSubject`: `other($p);` → false
  - `testThrownForwardIsNotSubject`: `throw new Oops($p);` → false
  - `testThrowWrappingForwardIsNotSubject`: `throw self::wrap($p);` → false
  - `testSecondParameterIsNotSubject`: params `'Cfg $a, Cfg $p'`,
    `return other($p);` → false
  - `testVariadicFirstParameterIsSubject`: params `'Cfg ...$p'`,
    `return other(...$p);` → true
  - `testMixedForwardSitesAreNotSubject`:
    `if ($c) { return a($p); } else { b($p); } return null;` with params
    `'Cfg $p, bool $c'` → false
- [ ] **Step 2: Cache test** `testEntryFromPreviousFormatIsAMiss` in
  `FileIndexCacheTest`: write an entry, rewrite its payload's `format` to `3`,
  assert `get()` misses.
- [ ] **Step 3: Run to verify failure** — `vendor/bin/phpunit --filter 'UsageClassifierTest|FileIndexCacheTest'`; expect undefined-method / format failures.
- [ ] **Step 4: Implement.** In `ForwardCollector::asForward()` compute
  `keepsResult` from the `CallLike` node: false when its `parent` is a
  `Stmt\Expression`, false when any ancestor before the first `Stmt` is an
  `Expr\Throw_`, else true. Extract it as a private method
  `keepsResultOf(CallLike $call): bool`. Bump `FileIndexCache::FORMAT` to 4.
  Fix every other `new ForwardSite(...)` call site (tests included).
- [ ] **Step 5: Verify** — `composer check` green.
- [ ] **Step 6: Commit** — `feat(#29): record whether a forward keeps the callee's result`

### Task 2: Stamp hop kinds and count subject hops

**Files:**
- Modify: `src/Chain/Hop.php`, `src/Chain/Finding.php`, `src/Chain/ChainTraversal.php`
- Create (if PHPMD flags `ChainTraversal` length/complexity): `src/Chain/ChainScore.php`
  holding the moved `scoredHops()`/`distinctClasses()` logic
- Test: `tests/Chain/ChainBuilderTest.php`, `tests/Chain/FindingTest.php`

**Interfaces:**
- Consumes: `ParamInfo::delegatesAsSubject()` (Task 1).
- Produces: `Hop` gains trailing `public readonly bool $subject = false`
  (copied by `withChanged()`).
- Produces: `Finding` gains `public readonly int $subjectHops` as the
  parameter right after `int $hops` (copied by `withChain()`), and
  `Finding::rideAlongHops(): int` = `hops - subjectHops`.
- Produces (if extracted): `ChainScore::of(list<Hop> $hops, list<Hop> $fullChain): ChainScore`
  with `readonly int $hops, int $subjectHops, int $classes`.

- [ ] **Step 1: Failing tests** in `ChainBuilderTest`, each building a tiny
  index from inline PHP like the existing tests:
  - `testSubjectChainCountsSubjectHops`: three static methods each
    `return self::next($p);` into a terminal that uses `$p` → `hops 3`,
    `subjectHops 3`, `rideAlongHops() 0`, every non-terminal hop `subject`.
  - `testMixedChainSplitsCounts`: the `$postUrl` shape (`media($embed, $url)`
    returning `$x ?? $this->fallback($url)`, `fallback($url)` returning
    `new R(self::link($url, 'x'))`, `link($url, $label)` returning
    `sprintf('%s', esc($url))` with `esc` a user function using its arg) →
    `hops 3`, `subjectHops 2`, kinds `[false, true, true]`.
  - `testParentDelegatorIsNeverSubject`: first-param
    `return parent::make($p);` hop → `subject false`, not in `subjectHops`.
  - `FindingTest::testRideAlongHopsIsTotalMinusSubject` and
    `testWithChainKeepsSubjectHops`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Chain` — expect failures.
- [ ] **Step 3: Implement.** In `ChainTraversal::walk()` pass
  `$param->delegatesAsSubject() && ! $this->isParentDelegation($forward)` as
  the hop's `subject`; in `record()` count subject hops among scoring
  (non-`viaParent`) hops. Update every `new Finding(...)` call site.
- [ ] **Step 4: Verify** — `composer check` green. No fixture changes yet
  (thresholds still read `hops`).
- [ ] **Step 5: Commit** — `feat(#29): classify chain hops as ride-along or subject`

### Task 3: Thresholds, option, config and CLI

**Files:**
- Modify: `src/Report/Thresholds.php`, `src/Console/Options.php`,
  `src/Console/ArgvParser.php`, `src/Config/ConfigLoader.php`,
  `src/Console/Application.php` (construction at line ~176, `--help` text),
  `tests/fixtures/fan-out-terminal/expected-findings.json`
- Test: `tests/Report/ThresholdsTest.php`, `tests/Console/ArgvParserTest.php`,
  `tests/Config/ConfigLoaderTest.php`

**Interfaces:**
- Consumes: `Finding::rideAlongHops()`, `Finding::$hops` (Task 2).
- Produces: `Options::$subjectLimit` (`?int`, default `null` = unset), set by
  `--subject-limit <n>` and config key `subjectLimit`; `withFormat()` copies it.
- Produces: `Thresholds::__construct(int $limit, ?int $warnLimit, int $minClasses = 0, ?int $subjectLimit = null)`
  and `public readonly ?int $subjectLimit` holding the **effective** value
  (`null` when disabled). `severityOf()` unchanged in signature.

- [ ] **Step 1: Failing tests** in `ThresholdsTest`:
  - `testLimitJudgesRideAlongHopsOnly`: limit 3, finding hops 3 / subject 1 → null at warn off.
  - `testSubjectLimitWarnsOnTotalHops`: limit 4, warn 3, subjectLimit 5, hops 5 / subject 4 → Warning.
  - `testErrorWinsOverSubjectWarning`: limit 2, warn 0, subjectLimit 3, hops 3 / subject 0 → Error.
  - `testDefaultSubjectLimitIsEight`: `new Thresholds(6, 4)` → `subjectLimit === 8`.
  - `testDefaultSubjectLimitClearsHighWarnLimit`: `(12, 9)` → 10.
  - `testDefaultSubjectLimitUsesLimitWhenWarnOff`: `(10, 0)` → 11.
  - `testExplicitSubjectLimitAtWarnLimitIsRejected`: `(6, 4, 0, 4)` → `InvalidArgsException`.
  - `testExplicitSubjectLimitAtLimitIsRejectedWhenWarnOff`: `(6, 0, 0, 6)` → exception.
  - `testZeroDisablesSubjectTier`: `(6, 4, 0, 0)` → `subjectLimit null`, a 20-hop all-subject finding → null.
  - `testMinClassesGatesSubjectTier`.
  - `ArgvParserTest::testSubjectLimitFlag`, `ConfigLoaderTest::testSubjectLimitKey`
    and `testSubjectLimitUnsetStaysNull`.
- [ ] **Step 2: Run** the three test classes — expect failures.
- [ ] **Step 3: Implement.** Keep the constructor body to guard clauses;
  extract `rideAlongBar(): ?int` and `effectiveSubjectLimit(?int): ?int`.
  Help line:
  `--subject-limit <n>       Warn on chains with >= n hops counting subject hops (default: max(8, warn-limit + 1); 0 = off)`.
- [ ] **Step 4: Update `fan-out-terminal`'s expected output**: the `$line`
  finding (origin `LineField::date`) disappears — `date(array $line, …)` is a
  subject hop, so 0 ride-along hops at `--limit 1`. Leave `$key` and
  `$decoded` untouched.
- [ ] **Step 5: Verify** — `composer check` green.
- [ ] **Step 6: Commit** — `feat(#29): judge limits on ride-along hops, add --subject-limit`;
  body notes the `fan-out-terminal` change and that `--limit` semantics changed.

### Task 4: Reporters

**Files:**
- Modify: `src/Report/FindingMessage.php`, `src/Report/TextReporter.php`,
  `src/Report/PrettyReporter.php`, `src/Report/JsonReporter.php`,
  `src/Report/SummaryReporter.php`, every `tests/fixtures/*/expected-findings.json`
  (header line only)
- Test: `tests/Report/FindingMessageTest.php`, `TextReporterTest.php`,
  `PrettyReporterTest.php`, `JsonReporterTest.php`, `SummaryReporterTest.php`

**Interfaces:**
- Consumes: `Hop::$subject`, `Finding::$subjectHops`, `Finding::rideAlongHops()`,
  `Thresholds::$subjectLimit`.
- Produces: `FindingMessage::hopClause(Finding $finding): string` —
  `"3 pass-through hops (1 ride-along, 2 subject) across 2 classes"` /
  today's text when `subjectHops === 0`; `describe()`, Text and Pretty headers
  all build on it (removes the triplicated clause).

- [ ] **Step 1: Failing tests:**
  - `FindingMessageTest::testHopClauseSplitsWhenSubjectHopsPresent` (exact
    string above) and `testHopClauseUnchangedWithoutSubjectHops`.
  - `TextReporterTest` / `PrettyReporterTest`: a subject hop line ends in
    `(subject)` (pretty: styled like `(parent)`); footer gains
    `, subject-limit: 8 hops` when enabled.
  - `JsonReporterTest`: header key order
    `limit, warnLimit, subjectLimit, minClasses, findings`; a subject finding
    has `hops, rideAlongHops, subjectHops` in that order and nodes with
    `kind` after `forwardLine` (after `changed` when `--changed-only`); a
    finding with no subject hop has none of the three keys.
  - `SummaryReporterTest`: "at or over the limit" counts by `rideAlongHops()`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Report` — expect failures.
- [ ] **Step 3: Implement**, then add `"subjectLimit": …` after `warnLimit`
  in every `expected-findings.json` (value = the fixture's effective limit,
  e.g. `8` for defaults, `null` where the fixture passes `--subject-limit 0`).
- [ ] **Step 4: Verify** — `composer check` green.
- [ ] **Step 5: Commit** — `feat(#29): report ride-along and subject hop counts`

### Task 5: Fixtures, frozen semantics and docs

**Files:**
- Create fixtures under `tests/fixtures/`: `subject-chain-below-subject-limit`,
  `subject-chain-hits-subject-limit`, `mixed-chain`, `ride-along-not-first-param`,
  `throw-is-not-kept`, `relay-discards-result`, `subject-mixed-forward-sites`
  (shapes as listed in the spec's "Fixtures to add"; `mixed-chain` uses the
  `$postUrl` shape, `ride-along-not-first-param` the `$options` shape)
- Modify: `docs/plan.md` (amend rule 4; add the hop-kind rule as rule 12 or
  the next free number), `README.md` (flags list, json sample header, a short
  "ride-along vs subject" paragraph), `docs/configuration.md` (`subjectLimit`
  row), `tests/Baseline/BaselineFilterTest.php`
- Test: `tests/FixtureTest.php` picks fixtures up automatically.

- [ ] **Step 1:** Add each fixture (src + `phptramp-args.json` +
  `expected-findings.json`), run `vendor/bin/phpunit tests/FixtureTest.php`
  after each and confirm the expected output is what the spec predicts, not
  what the code happens to print.
- [ ] **Step 2:** `BaselineFilterTest::testBaselineStillMatchesChainThatTurnedSubject`
  — fingerprint of the `mixed-chain` finding is identical with `subject`
  flags on and off.
- [ ] **Step 3:** Docs as listed; plan.md wording mirrors the spec's "The rule".
- [ ] **Step 4: Verify** — `composer check` green.
- [ ] **Step 5: Commit** — `test(#29): fixtures and frozen semantics for subject delegation`

### Task 6: Dogfood validation and PR

- [ ] **Step 1:** Follow the dogfood memory: throwaway `git worktree` of
  simple-feed-reader at `dd4f277`, its own `composer install`, run this
  branch's `bin/phptramp --no-cache --format text --color never` from its
  `backend/`. Expected: exactly 3 warnings — `$options` ×2 and
  `$durationInSeconds`. Anything else: stop and report, do not tune.
- [ ] **Step 2:** `git fetch origin main && composer infection:diff` green.
- [ ] **Step 3:** Remove the worktree; open the PR into `develop` with
  `Closes #29`, the before/after table, and a "Behaviour change" note that
  `--limit`/`--warn-limit` now count ride-along hops (the release workflow
  turns PR descriptions into the changelog).
