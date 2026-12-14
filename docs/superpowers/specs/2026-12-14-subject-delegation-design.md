# Score subject delegation apart from ride-along tramp data

Design for [issue #29](https://github.com/larspohlmann/phptramp/issues/29).
Status: approved 2026-12-14.

## Problem

Dogfooding on simple-feed-reader (commit `dd4f277`, config `limit 4`,
`warnLimit 3`, `minClasses 2`) gives 10 warnings at 3 hops. A hand review found
that most of them share one shape that is not tramp data: the forwarded value
is **the thing each method works on**, and each method hands it one layer down
and keeps what comes back — a layered parse or transform.

```php
public static function parseTrackingFreeTarget(string $html): ?string
{
    return TrackingFreeUrl::stripTrackingIfSet(self::parseTarget($html));
}
```

Tramp data is the other shape: a method works on *other* inputs and carries the
value only so something further down can read it.

```php
private function media(JsonNodeModel $embed, string $postUrl): RenderedEmbedModel
{
    $rendered = match ($embed->type()) { /* works on $embed */ };
    return $rendered ?? $this->fallback($postUrl);   // $postUrl just rides along
}
```

Today frozen rule 1 counts both as identical pass-through hops.

## Intent

Subject chains are not to be silenced — a very long one is still worth a look.
They should **only be reported once the chain gets long**, while ride-along
chains keep being reported at today's thresholds.

### Goals

- Separate the two shapes with a cheap, syntactic, explainable per-hop test.
- `--limit` / `--warn-limit` judge ride-along hops; a new `--subject-limit`
  judges whole-chain length.
- Existing fixture findings stay as they are, with one deliberate exception
  (`fan-out-terminal`'s incidental `$line` finding, see "Fixture impact").

### Non-goals

- A semantic notion of "what a method is about". The test is a shape test and
  will misjudge some hops; misjudging a hop as subject *delays* its report
  (subject limit), it never drops it.
- Rule 2 of the originating proposal (a static factory forwarding into a
  storing constructor counts as use) — not needed, see "Rejected".
- Field tramping, auto-fix, any second production dependency (standing
  non-goals).

### Anti-goals

- Losing the README's canonical finding (`$config` through `handle` →
  `process` → `run` → `new Mailer`). Every one of those hops has `$config` as
  its only parameter, which is why "first parameter" alone cannot be the test.
- Losing the `$options` chain in simple-feed-reader's `FailoverRequestSender`
  (real tramp, the regression case for this change).

## The rule

### Hop kinds

Every hop (a node that scores under frozen rule 4 — `parent::` delegators keep
scoring nothing) gets a **kind**:

- **subject** — both hold:
  1. the forwarded parameter is the node's **first declared parameter**
     (position 0; a variadic first parameter counts), and
  2. **every** forwarding call site of that parameter in the node **keeps the
     callee's result**: the call is not a bare expression statement. Kept means
     the call sits inside a larger expression — a `return`, an assignment, an
     argument, an operand, a method chain, a `new`. One exception: a forward
     whose value ends up only in a `throw` (`throw new X($p)`,
     `throw self::wrap($p)`) is **not** kept — the value leaves the method, and
     nothing is built on it and handed back. *(Design call after the builder
     check: keeps `parent-delegation-external-base` intact, and exception
     context carried down to a throw site is a common real ride-along.)*
     Edge cases not listed (`echo`, `??`, property assignment, nested calls)
     count as kept — the conservative side (fewer findings).
- **ride-along** — any other hop.

A `parent::` delegator node (frozen rule 4) has **no kind**: it scores neither
count, exactly as today.

Why both conditions: the first parameter marks what the method works on; the
kept result marks that the method builds on what the callee returns. A relay
that fires and forgets (`$this->next->run($config);`) is the textbook tramp
shape whatever the position, and stays ride-along.

### Scoring and thresholds

- `Finding` carries `rideAlongHops` and `subjectHops`; `hops` stays the total.
- `--limit` (error) and `--warn-limit` (warning) compare against
  **`rideAlongHops`**. This amends frozen rule 4.
- New `--subject-limit <n>`, config key `subjectLimit`: a chain whose **total**
  `hops` ≥ n is reported as a **warning**. Default **8**; `0` disables it.
  When several tiers fire, the most severe wins.
- `--min-classes` gates every tier, unchanged (classes still count the
  terminal's class).
- **The lowest ride-along bar** is `warnLimit` when it is enabled, otherwise
  `limit` when that is enabled, otherwise none. `subjectLimit` judges *total*
  hops, so it must sit above that bar — else a pure ride-along chain would be
  warned by the subject tier before (or instead of) the tiers the user set.
- **Explicit `subjectLimit`** (flag or config) that is positive and ≤ the bar:
  `InvalidArgsException`, like the existing warn-below-limit guard.
- **Unset `subjectLimit`**: the effective default is `max(8, bar + 1)`, so an
  existing config with e.g. `limit 12, warnLimit 9` keeps working after the
  upgrade without touching the new option. With no bar at all the default is 8.
  *(Design call after the builder check.)*

### Output

- Headline when the chain has any subject hop:
  `$postUrl: 3 pass-through hops (1 ride-along, 2 subject) across 2 classes`.
  With no subject hop the headline stays byte-identical to today, so text,
  github, checkstyle and sarif samples in the README do not change (the json
  sample gains the `subjectLimit` header).
- Text/pretty: each hop line marks subject hops (e.g. a trailing `(subject)`).
- JSON, following the `changed` field's precedent (emitted only when it
  applies): a finding with at least one subject hop gains `rideAlongHops` and
  `subjectHops`, and each of its scoring nodes gains
  `kind: "ride-along" | "subject"` (terminal and `parent::` nodes: none).
  Findings without subject hops serialize exactly as today. The top level
  always gains the effective `subjectLimit` next to `limit` / `warnLimit` —
  a threshold is part of the report header like the other two — so every
  `expected-findings.json` changes by that one header line, mechanically, in
  the commit that adds it. *(Design call after the builder check.)*
- github / checkstyle / sarif reuse `FindingMessage`, so they pick up the
  headline change for free.
- Baseline fingerprints are unaffected (they exclude counts and intermediate
  hops by design).

## Validation against simple-feed-reader `dd4f277`

Counted by hand with the rule above; ride-along / subject per chain:

| Chain | Steps (kind) | r / s | Today | After |
|---|---|---|---|---|
| `$options` ×2 | entry r, `sendDirectJudgedAs` r, `sendPinnedFamilies` r | 3 / 0 | warn | **warn** |
| `$durationInSeconds` | `inEpisode` r, `read` r, `startingBefore` r | 3 / 0 | warn | **warn** |
| `$query` | `buildPage` r, `fromAnswers` r, `matcher` s | 2 / 1 | warn | quiet |
| `$description` | `fromTitleAndDescription` r, `cutDescription` s, `cut` s | 1 / 2 | warn | quiet |
| `$feedUrl` | `buildExportUrl` s, `parseAuthorDid` s, `parseAuthor` r | 1 / 2 | warn | quiet |
| `$postUrl` | `media` r, `fallback` s, `linkParagraph` s | 1 / 2 | warn | quiet |
| `$html` | `findQuotedTarget` s, `parseTrackingFreeTarget` s, `parseTarget` s | 0 / 3 | warn | quiet |
| `$network` ×2 | origin s, `profileFeedsWithImageDue` s, `NetworkScope::profiles` s | 0 / 3 | warn | quiet |

10 → 3 warnings. `$postUrl` was first listed as must-warn; the user agreed on
2026-12-14 to reclassify it as one ride-along hop plus two subject hops, so it
is quiet at this length by design. `$durationInSeconds` was first listed as a
false positive, but `read()` never touches `$endSeconds` — it is genuine
ride-along and is correctly kept.

### Fixture impact

A php-parser scan of `tests/fixtures/*/src` found two hops that forward their
first parameter and keep the result:

- `parent-delegation-external-base`: `throw new ThinException($previous)` —
  not kept under the `throw` exception, so unchanged.
- `fan-out-terminal`: `LineField::date(array $line, string $key)` returns
  `new \DateTimeImmutable(self::string($line, $key))`. For `$line` this is a
  genuine subject hop (parse a line into a date), so its incidental
  `$line` finding (1 hop, limit 1) goes quiet; `$key` (second parameter) and
  the fixture's actual subject, the `$decoded` fan-out terminal, are
  unaffected. Update the expected output and say so in the commit — it is the
  first in-repo example of the new rule.

Every other fixture forwards by bare statement, so its findings are unchanged
apart from the new `subjectLimit` header line.

## Approaches considered

- **A. Half-cost subject hops** — one score, subject hops weigh ½. No new
  option, but a fractional score is harder to explain in output and config.
- **B. Separate subject limit** — *chosen by the user.* Two counts, each with
  its own threshold; more control, clearer output, one new option.
- **C. Only raise thresholds** — delays real tramp data as much as subject
  chains; works against the goal.

## Rejected parts of the originating proposal

- **Exclude the terminal's class from `--min-classes`.** Both `$options`
  (`FailoverRequestSender` → `EgressOptions::merge`) and `$postUrl`
  (`PostEmbedRenderer` → `HtmlEscape::text`) reach their second class only at
  the terminal; at `minClasses 2` this would have filtered out the real
  findings.
- **Static factory into a storing constructor ends the chain.** Under this
  design `NetworkScope::profiles($network)` is already a subject hop, so the
  `$network` chains go quiet without changing rule 3. Left out to keep the
  change small; can be revisited on its own.

## Frozen-semantics changes (docs/plan.md)

- **Rule 4** amended: the threshold metric is ride-along hops; total hops are
  judged by `--subject-limit`.
- **New rule** (next free number): the hop-kind definition above, with the
  "every forward site keeps the result" condition and the variadic case.
- Each is a fixture (below).

## Fixtures to add

1. `subject-chain-below-subject-limit` — three subject hops (first param,
   `return callee($p)`), quiet at default limits.
2. `subject-chain-hits-subject-limit` — same shape, `subjectLimit` lowered so it
   warns; headline shows the split.
3. `mixed-chain` — the `$postUrl` shape: one ride-along hop then two subject
   hops; asserts counts and per-hop kinds in JSON.
4. `ride-along-not-first-param` — the `$options` shape (value last, `return
   callee(…, $p)`): stays ride-along, still warns.
5. `throw-is-not-kept` — first param, `throw new X($p)`: stays ride-along.
6. `relay-discards-result` — first param, but bare statement forward: stays
   ride-along (guards the README case explicitly).
7. `subject-mixed-forward-sites` — first param, one site keeps the result and
   one does not (exclusive arms): ride-along.
8. Thresholds / config unit tests: explicit `subjectLimit` at or below the
   bar rejected (bar = `warnLimit`, then `limit`); unset default is
   `max(8, bar + 1)`; `0` disables; most severe tier wins.

## Left to the builder

- Where "result kept" is recorded — most naturally a flag on the forward
  occurrence collected at index time (`ForwardCollector` / `ForwardSite`), so
  the cache carries it; the hop kind is then resolved in `ChainTraversal`.
- Exact text/pretty marker for subject hops, as long as hops without it render
  as today.
- Docs to update: `README.md` (flag list, a short "subject vs ride-along"
  paragraph), `docs/configuration.md`, CLI `--help`, `CHANGELOG` note that
  `--limit` now counts ride-along hops (behaviour change for 0.3.0).
