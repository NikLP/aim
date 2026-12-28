# Tests and evals

Everything still to be tested or evaluated, in one place. Status as of
2026-10-16. Items are gathered from [TODO.md](TODO.md), the ADRs and
`tests/ingest-test/`; the source is named on each so the original can be
updated when one is done. Hosted Jev takes synthetic or public data only
(ADR-0021 addendum).

## Three kinds of test (do not confuse them)

| Kind | Goes through | Lives in | Answers |
| --- | --- | --- | --- |
| **A. Model evals** | The configured provider through Drupal (`decision-eval.php`, `aim.backend.decision`), fixed hand-written sets, no aim write path. Never the model's API directly. | `modules/aim_benchmark/scripts/` | Can the model make this judgment at all? |
| **B. Module runs** | The module: `drush aim:remember` / `aim:extract` / `aim:consolidate` / `aim:recall` on a snapshot, real backends, real queue. | `tests/ingest-test/`, `aim_benchmark` commands | Does aim, wired to a model, do the right thing end to end? |
| **C. Automated tests** | PHPUnit (kernel/unit, one functional), every model step faked. Command in DEVELOPING.md. | `tests/src/`, `modules/aim_chatbot/tests/`, `modules/aim_tool/tests/` | Does a class behave, without a live site? |

The drift audit (ADR-0043) so far is type A only. Nothing in aim calls it
yet, so a pass there says nothing about the module.

## Done

- A. Drift audit, real passages: `decision-eval-drift-real.json`, 62 pairs
  from public library, council, community-centre and charity-shop pages.
  Hosted `jev-latest`: contradiction recall 28/28, precision 28/28, 0 false
  alarms in 34 non-contradicting pairs (ADR-0043 addendum).
- A. Borderline labels (ids 14, 37, 39, 48) adjudicated 2026-10-04 as worth
  human review, so they stay CONTRADICTS.
- A. `classifyPair`/`verifyMerge`/gate sets (`decision-eval-sets.json`,
  `decision-eval-merges-hard.json`, `decision-eval-real-pairs.json`): hosted
  Jev 23/24 pairs, 25/25 real pairs, merges and gate AUC 1.00 (ADR-0021,
  ADR-0021 addendum). Local models parked.
- B. Live verification of the embedding cache (ADR-0017), top-N
  consolidation dry run (40 vs 86 decisions), Ollama vs hosted recall
  latency (33-35 ms vs 450-540 ms, `aim_benchmark`).
- B. Demo pre-flight (`recipes/aim_demo_library/preflight/preflight.js`, run
  from the site wrapper `demo/preflight.js`): site, a call to each configured model, vector index,
  the OAuth handshake, all scopes over MCP, MCP abstention, save-then-search
  and the chat widget in a browser. A whole-site health check, not a
  regression suite.

## Next: model evals (A)

1. **Drift audit, facts from someone else.** The last condition before the
   content index work starts (ADR-0043). About 15 passages from the real
   set; a person other than the prototype author writes one fact each, as
   staff would say it (vague, partial, wrong in small ways). Score with the
   same script (`--drift-set`). Existing facts skew towards crisp numbers
   and times, so this is the test that can still lower precision. About 10
   minutes of writing.
2. **Literal-candidate check.** A typed per-fact question: "is this a single
   exact value that lives in one authoritative place?" (ADR-0043 open
   question, ADR-0040). Seed a labelled set from the 62 real pairs, split
   into value-shaped (rates, limits, periods, emails, hours) and
   policy-shaped (alcohol with permission, exceptions, tiers). Needs its
   own precision check, with labels not written by the question's author.
3. **Human labels for the drift set.** The blind labeller was a second
   model and agreed 62/62, which is not human-independent. Spot-check 10 to
   15 items by hand, starting with the 15 it marked below full confidence
   (ids 8, 9, 14, 16, 19, 20, 27, 34, 37, 38, 39, 44, 48, 58, 62).
4. **Groundedness set** (ADR-0037): passage plus candidate fact, labeled
   supported / unsupported / misattributed. Needed before the grounded
   check build (TODO).
5. **Harder UPDATE/NOOP pairs** and the **gold sets** TODO item (a)-(c):
   15-25 hand-written pairs per ADD/UPDATE/NOOP with hard
   negatives, human-verified labels; merge set from mutated good merges;
   site-context contradictions for the `gate` set.
6. **Pass bar** (ADR-0021 open question 2): decide before scoring, e.g.
   "decision path within X points of chat accuracy at under Y s per pair".
7. **Extend `decision-eval.php`:** confusion matrix by confidence bucket and
   a cost-weighted threshold sweep (a wrong UPDATE loses data, a missed
   merge is cheap).
8. **Can a small local model extract?** (`adr/model-call-budget.md`):
   untested for extraction and merge writing; decides whether any step
   can leave the frontier model.

### Literals (ADR-0040)

Run these before anything past Phase 3 of the build plan. All are type A
unless noted; synthetic data only for hosted Jev.

1. **Chooser accuracy and latency by menu size.** One Decision API
   `ChoiceQuestion` over 50, 200 and 500 key-plus-gist options, hosted Jev
   and local. Record per-option probability reliability, time per call
   including and excluding network, and whether a static menu prefix is
   reused (Ollama prefix reuse, hosted prompt caching). Also check the
   unsourced "15-80 ms p50 on a warm GPU" figure against the real model and
   a menu-length prompt.
2. **Literal gold set.** Queries per literal (generate with
    `aim_benchmark`, add hand-written hard ones), with approved aliases as
    known query-to-literal pairs. Compare (1) keyword with hand-written
    synonyms, (2) embedding gate only, (3) gate plus chooser. Score recall@1,
    miss rate, wrong-confident rate, and the share of queries each tier
    absorbs. The design only pays off if the cheap tiers absorb most
    traffic.
3. **Embedding gate in PHP.** Cosine compare time at 200, 2,000 and 10,000
    stored vectors, to find where a real vector index is needed. Tune the
    "nothing close" floor and the top-hit margin on near-neighbor pairs
    ("reservations phone" versus "main phone"). Also the non-literal
    question rate: how often the gate returns `none` without a chooser call.
4. **Second-language gold set.** A query in one language against gists in
    another, to confirm the multilingual claim before it is made.
5. **Staged choice versus flat menu** (only if item 1 shows the flat menu
    failing): group-then-literal and chunked menu, round-1 misroute rate.

## Next: module runs (B)

1. **Ingest test, end to end.** `tests/ingest-test/` (85 synthetic facts,
   `expected.json` gives the intended outcome per fact: new, restatement,
   update, contradiction, junk, blocked). Snapshot first
   (`ddev snapshot --name pre-ingest-test`), run `aim:remember --file`,
   `aim:extract` on the three prose files, `aim:consolidate`, diff against
   `expected.json`. No recorded run exists.
2. **PHP replay command** in `aim_benchmark`: the same pairs through
   `ChatBackend` and `DecisionBackend`, grouped by `setRunId()`, for
   accuracy, time and tokens (TODO). This is the missing bridge between
   type A and type B; the drift audit should get a module path the same
   way once the content index exists.
3. **Real (non-dry) consolidation run** and a queue-worker check of top-N
   consolidation (TODO, ADR-0036).
4. **Jev token reporting live** (`AimCallLogSubscriber` is built,
   Jev's reporting is not confirmed) and confirm the Anthropic key in
   watchdog is rotated and the entries cleared (TODO).
5. **Decision guardrails:** how a caller attaches a guardrail set to a
   Decision call, and that the built-in length and regex plugins really
   run for it. Plugin code not opened (TODO).
6. **Baselines** (none exist, so no improvement can be claimed): merge
   fidelity review of dry-run UPDATE rows on a snapshot copy; a
   disclosed LongMemEval slice (50-100 questions) for recall precision,
   knowledge-update correctness and abstention; recall payload size vs
   full-history tokens; duplicate rate. Then tune `recall_max_distance`
   and `compare_distance` against them, counting hosted calls (every
   compared pair but identical text is one, since 2026-10-27).
7. **Retrieval at scale** (open question #5): `aim:benchmark` at thousands
   of facts. Re-verify the `getVdbIds()` limit-10 shim (#3626257) before
   relying on deletes for retention.
8. **Filter behavior in HNSW** (ADR-0019): whether a `retired`-style
   unselective filter degrades like `site` does, and whether the optimizer
   picks a BTREE on it. Validate against exact ground truth with
   `aim:benchmark`.
9. **Pinned until tested:** recency/importance re-rank (needs a gold set),
   time-limited facts not UPDATE-merged into permanent ones.
10. **Unverified, from ADRs:** whether ECA exposes a blockable event for
    config-entity changes (ADR-0035); whether `remember()`-style direct
    entity writes run Guardrails (DEVELOPING.md); whether scope-access
    refusal holds through Annotations (ADR-0026).

## Automated tests (C)

Kernel and unit tests, plus `AimPersonalRecipeTest`, a functional test
that applies the recipe to a fresh test site. Kernel tests extend `Kernel/AimKernelTestBase` (module list, schemas, default settings). None calls a provider (`FakeDecisionBackend`, which answers
from scripted values; `ScriptedMergeConsolidationService` stands in for the
merge writer's chat call; the vector search is stubbed by
`FakeVectorSearchTrait`, since the real server needs MariaDB vectors).

| Class | Covers |
| --- | --- |
| `Kernel/AimRecallFilterTest` | Untrusted, retired and expired facts excluded; scope, subject and user filters; order, limit, max distance, gap |
| `Kernel/AimRecallLiteralTokensTest` | `[literal:key]` resolved per viewer, withheld or `[redacted]`, read live (ADR-0040); Drush's `accessCheck: FALSE` still withholds restricted literals (tokens resolve as anonymous there) |
| `Kernel/AimPrivacyTest` | User-scope visibility: strangers, shared role, role-visibility matrix, administrator, bypass |
| `Kernel/AimScopeBehaviorTest` | Shipped scope config, case ID minting, `requires_account`, entity-scope view access, role visibility, expiry sweep |
| `Kernel/AimConsolidateTest` | Near-duplicate retire, dry run, distant facts, scope separation, retired facts ignored, untrusted facts not compared, trusting a fact queues it; an UPDATE's merge gets the grounded check (passage, stored score, no call when off) and demote keeps both facts below the threshold |
| `Kernel/AimGroundingTest` | Starting trust from the writer's permission (remember() and the add form's default), grounded check modes (record, demote, off), demote never promotes, fail-closed, no model means no check, one call per batch |
| `Kernel/AimIngestTest` | Ingest form lines and JSON modes, validation, per-scope create checks (form and extraction) |
| `Kernel/AimFactRevisionTest` | Revision policy: a revision only on a text change, score cleared, metadata kept on in-place saves (ADR-0064) |
| `Kernel/AimTrustActionTest`, `AimRetireActionTest` | Bulk trust/retire actions and their access checks |
| `Unit/AimEmbeddingCacheSubscriberTest` | Embedding cache hit, bypass, key identity (ADR-0017) |
| `Unit/AimCallTagsTest` | Every `aim_*` call tag (the `ChatBackend` constant and inline calls anywhere in `src/`) is in `ai_logging`'s prompt-logging list |
| `Kernel/AimTunedModelsTest` | The `aim:status` warning that a threshold was measured on another model, and the settings form recording the model for a changed one (`AimTunedModelsCheck`) |
| `Unit/AimModelCallLoggingCheckTest` | The `aim:status` model-call logging check (`AimModelCallLoggingCheck`) |
| `aim_chatbot/.../AimChatbotRecallContextSubscriberTest` | Recall in code before the chat model |
| `aim_tool/.../Kernel/AimToolPermissionsTest` | Tool permissions, per-scope create checks, source from the invoker with the same trust for every invoker, reply notes, schema |

Run (needs a separate `phpunit` database, see DEVELOPING.md's "Running the
tests"):

```bash
ddev exec "cd /var/www/html && SIMPLETEST_DB='mysql://db:db@db/phpunit' SIMPLETEST_BASE_URL=http://web vendor/bin/phpunit -c web/core/phpunit.xml.dist web/modules/custom/aim/tests web/modules/custom/aim/modules"
```

Still to write:

1. Consolidation beyond the near-duplicate sweep: top-N neighbors and the
   verifier threshold (the retire path and the merge path's grounding are
   covered).
2. A stale-`drush cim` guard: scope `plugin` reverted to null must fail a
   test, not fail silent (`testShippedScopeConfig` checks the shipped
   config, not the live one).
3. MCP transport: `aim_tool_oauth`'s scopes and the bridge (no tests; the
   site's pre-flight covers them end to end).

## Literals: automated tests (C)

The module now exists with its own tests (`literals/tests/`, see its
TESTS.md). These design-time items may now be covered there; check it
before writing them again:

- No candidate the caller cannot view reaches the chooser or the result
  (access filter runs first, ADR-0040 "The parts, settled").
- Tokens check view access and carry cache contexts and tags; a cached page
  never serves a staff value to another user; only the published revision
  resolves.
- Key unique per pool; tier 0 exact key and alias lookup; outcome cache
  keyed by permission set and invalidated by the literal's tags.
- A stored vector with a different embedding model ID is ignored by the
  gate and queued for re-embedding.

## Open, not started

- Retrieval of the right passage from a full page (the content index part
  of ADR-0043). The real drift set uses short quoted passages, so this is
  untested.
- Unrelated pairs that Jev calls SUPPORTS (3 of 17). Harmless to the audit,
  but watch whether it grows on vaguer facts.

## Decision rule (ADR-0043)

Build only if contradiction precision stays high enough that a reviewer
would not switch the audit off: no more than about 1 false alarm in 10
findings. If model eval A1 misses that, park ADR-0043.
