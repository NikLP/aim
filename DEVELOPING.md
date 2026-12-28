# AIM - Developer Reference

Developer-focused reference: commands, API, runbooks, and gotchas worth
not rediscovering. For the pitch and requirements see
[README.md](README.md); for architecture decisions and operating rules
see [CLAUDE.md](CLAUDE.md).

This covers the `aim` core module only. Each submodule carries its own
README.md/CLAUDE.md/DEVELOPING.md:
[aim_chatbot](modules/aim_chatbot/DEVELOPING.md),
[aim_tool](modules/aim_tool/DEVELOPING.md),
[aim_tool_oauth](modules/aim_tool_oauth/DEVELOPING.md).

---

## Drush commands

### `aim:remember` - CLI agent adapter

For a caller (Claude Code, or any agent) that already decided what's
worth remembering - no extraction LLM round-trip. See
[ADR-0006](adr/resolved/0006-agent-native-write-path.md) for why this exists
alongside `extract()`.

```bash
drush aim:remember <text> --uid=<uid> [--scope] [--subject] [--source] [--category] [--asserted] [--expires] [--target-type] [--target-id] [--file]
```

- `--uid` is required (the uid-0 write ban): the account the write runs
  as, through core's `account_switcher`. It gets the web paths' checks:
  `create {scope} aim facts` per fact, and the fact starts trusted only
  if the account may trust it (ADR-0065); otherwise the message says it
  waits for review. Missing, `0`, unknown or blocked is refused. This is
  consistency, not authentication: anyone on the shell can name any uid.
- Validates scope, creates the fact directly, prints its ID. A single
  fact goes through `rememberBatch()` like `--file`, so both share the
  create check.
- `--category` resolves one term name (one category per fact,
  ADR-0059) against the `aim_category` vocabulary (admin-curated - a name with no matching term
  is skipped, never auto-created).
- `--asserted` sets when the fact became true in reality if different
  from today (any `strtotime()`-parseable string); empty means "same as
  created".
- `--target-type`/`--target-id` name the referenced entity for
  `scope=entity` (e.g. `--target-type=node --target-id=42`); ignored for
  every other scope. See [ADR-0027](adr/resolved/0027-entity-scope.md).
- `scope=case` resolves `--subject` on save (`AimScopeCase::resolveSubject()`,
  via `AimHooks::factPresave()`, so the add form gets the same): a subject
  some fact of the scope already has is kept as is; a new one is a case
  name, turned into an ID under the scope's `prefix` setting (default
  `case-`, on the scope's edit form: `Site redesign` becomes
  `case-site-redesign`, max 64 chars); none mints one
  (`case-<8 hex chars>`, from Drupal's `uuid` service). The success
  message (and `aim_tool`'s `aim_remember` reply) surfaces the resolved ID
  so later calls can pass it back as `--subject` to append to the same
  case. Two callers naming a case the same join one case, by design; a
  mistyped ID starts a new one.
- `scope=user` requires a real account (`--subject` resolved via
  `resolveAccountByUid()`, uid only - no username fallback on write paths,
  to avoid a typo'd username silently misattributing a fact). See
  [ADR-0007](adr/resolved/0007-user-scope-requires-real-account.md).

### `aim:recall` - semantic query

```bash
drush aim:recall <text> [--scope] [--subject] [--subject-uid] [--limit] [--max-distance] [--include-untrusted] [--uid] [--format]
```

Real semantic query against `aim_vector_index`. `--format=json` for a
parsing caller. **`score` is a cosine *distance*, not a similarity** -
0.0 for an identical embedding, larger the less similar; lower is a
better match. The table column is labeled `Distance`; the JSON key stays
`score` to match search_api's own naming. Raw by default (the nearest
facts however far, which is what calibrating the cutoff needs);
`--max-distance=0.48` drops matches past that distance, as the chatbot and
the MCP tool do by default with `aim.settings:recall_max_distance`.

Untrusted facts (ADR-0065) are excluded unless
`--include-untrusted` is given - the way to review what waits for review (also the facts list's Trusted filter; `aim:status` shows the
count). Reviewers use `/aim/review` (see "Admin UI").

`--uid=<uid>` runs the whole recall as that account (`0` for anonymous), as
chat and MCP do: only the facts it may view, and `[literal:key]` tokens
resolved as it, so a restricted value shows only to an account allowed it.
Use it to check what a given person or role gets. Without `--uid` Drush has
no viewer: the search skips entity access, so every fact is found, but
tokens resolve as anonymous and a fact naming a restricted literal is
withheld from the output (not shown with the value); the table format
prints a note saying so (`--format=json` stays clean). The site-wide
`show_redacted_facts` debug setting would show it as `[redacted]`, but chat
and MCP viewers get the same change, so leave it off outside a debugging
session.

Both commands live on `AimCommands`, backed by `AimMemoryManager` (also
used by `aim_tool` and the chatbot).

### `aim:extract` - LLM-driven extraction

```bash
drush aim:extract <file> --uid=<uid> [--provider] [--model] [--source] [--index] [--subject-uid]
```

`--uid` as for `aim:remember`: candidates in a scope the account may not
create in are dropped and counted, and the grounded check applies, since
a model wrote these facts.

Sends the file to a chat provider with a structured-JSON-schema request,
creates one `AimFact` per returned item (scope/subject classified by the
model). The source file itself is never stored - only the extracted
facts persist. `source` is a short provenance pointer.

The structured-output schema's `scope` enum is built from
`extractableScopes()` at call time: `allowedScopes()` less any scope
whose plugin declares fields of its own (entity's target), since a
candidate carries only scope, subject and text and such a fact would
always be refused. A scope added as an `aim_scope` config entity is
extractable with no code change.

`--subject-uid` (uid only) attaches every model-classified `scope=user`
candidate to that one real account; without it every `scope=user`
candidate is skipped (with a warning) - extraction never attempts to
match the model's own freeform subject text against the accounts table.
See [ADR-0011](adr/resolved/0011-extraction-explicit-subject-uid.md) for why the
match can't be model-guessed.

### Ingest form

`/admin/content/aim-facts/ingest` (`AimIngestForm`, permission `ingest aim
facts`) shares one code path with drush: `AimRememberService::ingestText()`
(`aim:extract`), `rememberBatch()` (`aim:remember --file`, and the form's
one-fact-per-line and JSON modes), `parseFactFields()`. The form passes its
user as `$writer`, so each fact needs its scope's `create {scope} aim facts`
(`checkCreateAccess()`): the one-per-line scope list shows only those
scopes, a JSON entry outside them is an error, an extracted candidate
outside them is dropped and counted as `denied`. Drush passes its `--uid`
account the same way. In one-fact-per-line mode the Subject and target
inputs show only for the scopes whose fact form shows those fields (built
per scope through `EntityFormDisplay::collectRenderDisplay()`, so the
plugins decide), with the chosen scope's own description as help. Uploads are read
from the request and never saved as a File entity; capped at 100 KB
(`AimIngestForm::MAX_BYTES`). Submit is synchronous; consolidation stays
queued. Test data: `tests/ingest-test/`.

**Skill:** `skills/aim-discovery/` ("the grill") - a structured
discovery interview that distills each topic into a summary and runs it
through `aim:extract`, mostly `scope: site`. An agent reaches memory
through the MCP connector's `aim_brief`/`aim_recall`/`aim_remember` and
their server instructions, not a skill.

### `aim:consolidate` - dedup/merge sweep

```bash
drush aim:consolidate [--scope] [--provider] [--model] [--compare-distance] [--dry-run] [--all]
```

On-demand sweep. Algorithm, schema, and thresholds in
[ADR-0005](adr/resolved/0005-consolidation-algorithm.md). Only trusted
facts take part, as candidate or neighbor (ADR-0065): an untrusted fact is
not queued on insert, and is queued when it becomes trusted
(`AimHooks::factUpdate()`, from the Trust action or the edit form), so a
draft is never merged into a trusted fact. A visitor repeating a known
fact therefore waits in the review queue rather than being retired as a
NOOP. The classifier decides ADD, UPDATE or NOOP; there is no RETIRE (a
junk filter is a guardrail on `aim_write_guardrails`). Pairs within
`compare_distance` (UI: Consolidation > Comparison distance, default
0.45, calibrated against `ollama__nomic-embed-text:latest`) are
compared: identical text (ignoring case, spacing and a final full stop,
`AimFact::hasSameText()`) is retired as a copy with no model call, and
every other pair gets one classification call. There is no automatic
merge by distance: distance cannot tell a correction from a reworded
duplicate (8 of 10 short contradicting pairs scored under 0.09, "borrow
up to 20 items" vs "up to 10" at 0.016, while `subq-snap-1.1` classified
all 18 test pairs right; site's `demo/recall-eval/auto-band.php`,
ADR-0036's 2026-10-27 addendum). The `auto_threshold` setting that did
that was removed. **Retune `compare_distance` if the embeddings model
changes.**

**Neighbors are found with the fact's stored vector** (`findNeighbors()`
through `AimVectorStore::getVector()`, the provider's raw embedding
field), so neither the sweep nor the queue makes an embedding call per
fact. The fact's text is embedded only when there is no single stored row
(not indexed yet, or chunked). Measured 2026-11-27 on 30 facts with hosted
`text-embedding-3-small` and a cold embedding cache: a dry-run sweep took
3 s, against 24 s re-embedding, with the same decisions (one hosted
embedding call is about 1 s from this site: a recall took 1.9-2.4 s with a
new query, 1.1-1.2 s with a cached one). Distances run
0.01-0.025 lower than through a re-embedded query (index-time embedding
input is not exactly the bare text: a fact's own text scored 0.008-0.019
against its row), so a pair just above `compare_distance` can now reach
the model; it never merges without one.

**Nothing is destroyed** (ADR-0005 addendum, 2026-10-01). Every outcome
that removes a fact from recall is a soft retire (`retired` set), so it
is auditable and reversible with the Un-retire action (which also clears
`superseded_by_reason`):

- `NOOP` (and identical text): candidate retired, `superseded_by` = kept.
- `UPDATE`: a **new merged fact** is created and both inputs are retired
  pointing at it. The old wording survives on the retired rows. Metadata
  carried over: scope, subject/user, target and owner from the kept fact;
  `asserted` from the candidate only; `source` from the candidate
  else the kept fact, `category` the same way; `trusted` only if both inputs
  were (always, as only trusted facts are compared); `expires` (equal on both, see below); `grounding_score` from the
  merge's own grounded check (see "Merge verification"), empty when
  grounding is off. The merged fact is queued for consolidation like any
  new fact.

**Deleting a fact** (`administer aim` only) is the one hard delete: the
row and its revisions go, and the index drops its vector row. Both
confirmation forms (`AimFactDeleteForm`, `AimFactDeleteMultipleForm`,
through `AimFactDeleteNotice`) point to Retire and list the retired facts
whose `superseded_by` is a fact being deleted: once it is gone, nothing in
recall says what they said. After the delete, `AimHooks::factDelete()` ->
`AimMemoryManager::factDeleted()` writes an audit line and, on those
predecessors, clears `superseded_by` (a dangling reference fails
validation on their next form save) and adds `successor_deleted: <id>` to
`superseded_by_reason`. They stay retired: the deleted fact may have been
wrong, and so may they. Un-retire them first if their content should
stay.

Facts with different `expires` (one dated, one not, or two different
dates) are never compared, so a temporary fact cannot be merged into a
lasting one and lose its end date (`findNeighbors()`; ADR-0036's
2026-10-27 addendum).
- `superseded_by_reason` (on the retired candidate's row only; JSON,
  never fact text): `decision`, `by` (`auto` or `model`), `score`,
  `provider`, `model`.

Retired facts stay out of the vector index (`aim_exclude_retired`), so
history costs no recall precision or index size. They are still personal
data: no parallel archive exists, the retention policy (TODO) is the later
answer.

**Merge verification** (2026-10-01). Guardrails check policy, not
fidelity, so an UPDATE's merged text must also pass `verifyMerge()`
before it is accepted, and then the grounded check (below); failure
downgrades the pair to **ADD** (keep both) and logs an audit line
(`@check` = `model`, `error` or `grounding`, never text).
Dry-run shows such rows as `ADD` with a non-empty "Merged text".
Settings (`aim.settings`, `/admin/config/aim/settings`):

- `merge_verify` (default on): a verifier model gets both inputs and the
  merge (`merge_verify_prompt`) and must confirm every detail survives
  and nothing is invented. Verifier errors count as failure.
- `activities.{extraction,consolidation,verifier}` = `{backend, provider,
  model}` (settings form, AI suite's `ai_provider_configuration`; Drush
  `--provider`/`--model` still override). Empty chat provider = the site
  default chat model (verifier: the classifier's own). `backend: chat`
  (default) runs the prompts above; `backend: decision` (consolidation and
  verifier only, needs an explicit model on a provider implementing
  `DecisionInterface`, on this site `systemone:subq` from
  `ai_provider_systemone`, whose connection IDs contain a colon) goes through `src/Backend/`:
  `DecisionBackend` calls `decision()`, `ChatBackend` is the bridge that
  renders the same `DecisionInput` as a structured-output chat prompt (one-hot
  choice answers, stated noul probability; no score questions). A decision
  classifier writes no text, so on UPDATE the site default chat model
  writes the merge (`merge_prompt`, tag `aim_consolidate_merge`); with no
  default chat model the pair is downgraded to ADD.
  The verifier is a noul `faithful` question, true at probability >= 0.5.
  Set the verifier to a different model so one checks the other. The
  decision backend's confirmation cutoff is `activities.verifier.threshold`
  (empty or 0 means 0.5; this site uses 0.9 for its decision model). A local decision
  model is parked, see [ADR-0021](adr/0021-jev-typed-decision-provider.md).
- Grounded check (`grounding_mode` not `off`, and a grounding model
  set): after the verifier passes,
  the merged text goes through `checkGrounding()` with the two inputs as
  the passage (kept fact first, one per line), and the score is stored on
  the merged fact as `grounding_score`, so a merge carries the same
  provenance as any checked write and is checked by a second, separately
  calibrated question.
  In `demote`, a score below `activities.grounding.threshold`, or a check
  that failed to run, rejects the merge like the verifier does (ADD, both
  facts stay live), rather than merging and marking the result untrusted,
  which would retire two good facts for one doubtful one; `record` only
  stores and logs the score. An audit line
  per merge (kept and candidate IDs, score, cutoff, mode). Measured
  2026-10-27 on a hosted SystemOne-compatible decision endpoint
  (`subq-snap-1.1`) over 16 real merges (the
  site's `demo/recall-eval/auto-band.php ground`): every correct merge
  scored 0.90 or more although it drops the superseded value, and each
  with one invented sentence added scored 0.07 or less, so the plain
  passage stays and `GROUNDING_QUESTION` is unchanged. The verifier
  (threshold 0.8) also rejected all 16 invented sentences, and 2 of the 16
  correct merges, both of which grounding passed.

Both check faithfulness to the inputs, not real-world truth. The shipped
consolidation prompt also says to choose ADD when unsure.

**Testing gotcha:** `drush aim:consolidate --scope=site` (any scope) acts
on every live fact in that scope, not just test facts you just wrote.
Take a `ddev snapshot` first, or use `--dry-run`; restore the snapshot
afterward (the apply path was live-tested this way 2026-10-01).

`--dry-run` still calls the model and prints the merged text in a
"Merged text" column (also for `BLOCKED`), for reviewing UPDATE fidelity
by hand. Identical text keeps the *older* fact and retires the newer one
with no model check.

The table lists only pairs where something happens or was refused:
UPDATE, NOOP, BLOCKED, and an ADD downgraded from a rejected merge (it
carries merged text). A plain ADD (pair judged unrelated, nothing
changes) is counted in the closing line and hidden; `--all` lists it too,
for tuning `compare_distance`. Same for a dry run and a real one.

**Automated path:** `AimConsolidateQueueWorker` (plugin ID
`aim_consolidate`) - `AimHooks::factInsert()` enqueues every new fact on
insert (any write path; skipped while syncing config), and a merged fact
queues itself the same way. Carries no `cron` key, so
`hook_cron`/`drush cron` never touches it - drain via:

```crontab
* * * * * ddev exec drush queue:run aim_consolidate
0 * * * * ddev exec drush aim:expire
```

The second entry is the expiry sweep (ADR-0057): `aim:expire` retires every
live fact whose `expires` date has passed (soft, like consolidation's
retirement). Set `expires` with `drush aim:remember --expires=2026-10-16`,
the `expires` field in a JSON/batch entry, or the `expires` input of the
chat and MCP remember tools (a `YYYY-MM-DD` calendar date; the fact is
retired after that day, and a date already past is refused).
`hook_cron` runs the same sweep as a backup (it is a cheap query with no
model call, so it stays clear of ADR-0003's no-`hook_cron` rule for
LLM-bound queue work); the crontab line just makes it prompt.

`processItem()` reindexes before consolidating, so a just-written fact is
searchable even on a site that turns `index_directly` off (see the
`index_directly` note under "Vector search").
Throws `SuspendQueueException` if no default chat provider is configured
- the runner releases the item and stops draining rather than failing
every remaining item one by one.

Manual trigger without a terminal: `drupal/queue_ui` at
`/admin/config/system/queue-ui` (per-queue "Run" button - deliberately
not a `cron` key, see [ADR-0003](adr/resolved/0003-async-processing-dedicated-crontab.md)).

**Retired facts are not in the vector index:** the `aim_exclude_retired`
Search API processor (`src/Plugin/search_api/processor/ExcludeRetired.php`)
rejects any fact with `retired` set, and Search API deletes a rejected
item from the server. Retiring a fact is a plain `save()` that re-tracks
it, so its row goes when it is next indexed (at once, with `index_directly`), and
clearing `retired` brings it back. `recall()`/`findNeighbors()` keep
their PHP `retired` (and expiry) checks as a safety net for that gap. Retired facts stay
`aim_fact` entities (audit trail, `superseded_by` edges, admin views) but are not
vector-searchable. Design, verification and rollout in
[ADR-0022](adr/resolved/0022-exclude-retired-facts-from-vector-index.md).

**Enabling the processor on an existing site:** `config/install` does not
re-run on an installed module. Enable it on the index (admin UI, or config
import), then purge the retired rows already indexed:

```bash
ddev drush php:eval '$ids = \Drupal::entityQuery("aim_fact")->accessCheck(FALSE)->exists("retired")->execute(); \Drupal\search_api\Entity\Index::load("aim_vector_index")->trackItemsUpdated("entity:aim_fact", array_map(fn($id) => "$id:en", array_values($ids)));'
ddev drush sapi-i aim_vector_index
```

**`user` is an indexed attribute with a BTREE index** (the field was
named `subject_uid` until 2026-09-28 - ADR-0018's
title and file name still say `subject_uid`, the field itself does not):
`recall()` (with `--subject-uid`) and user-scope `findNeighbors()`
filter by a `user` query condition, not in PHP. The column's BTREE index
(`idx_user`, which the provider adds to every filterable attribute
since 1.0.3, #3641260) is what
makes this exact: MariaDB's HNSW index post-filters, so without it a
selective filter returns short or wrong results. A user holding a large
share of the table (measured at 20% and 77%) is served by HNSW instead and
stays approximate (82 to 97% of the exact top-k), which is why `recall()`
still over-fetches 5x for a uid filter. Measurements and the limits of
the test in [ADR-0018](adr/resolved/0018-index-subject-uid-with-btree.md).

**`ai_vdb_provider_mariadb` runs unmodified, at 1.0.3 or later.** Until
2026-11-23 aim swapped in a subclass (`AimMariaDBProvider`) for three
provider bugs and the HNSW settings; 1.0.2 fixed all of them (#3609961
table exists, #3626257 the 10-row delete cap, #3626262 empty numeric
values, #3605665 `m`/`mhnsw_ef_search`), so the class and its alter hook
were deleted ([ADR-0023](adr/resolved/0023-hnsw-tuning-and-thin-provider-shim.md)'s
addendum). 1.0.3 (#3641260) gives every filterable attribute column a
BTREE index, which retired aim's own helper (`AimHooks::ensureColumnIndex()`);
aim's `composer.json` requires `^1.0.3`. Filtering on a field that is not
an attribute throws in 1.0.3 rather than being skipped, so a new recall
condition needs its field set to `attributes` first.

**Scores are similarity, aim's settings are distance.** Since 1.0.2 a
Search API result's score is the cosine similarity floored at 0 (higher is
closer), as `ai_search` expects; 1.0.1 passed MariaDB's raw distance
through. aim's thresholds (`compare_distance`, `recall_max_distance`,
`recall_gap`), recall rows' `score` and `aim:recall`'s Distance column stay
in cosine distance: every read goes through `AimMemoryManager::distance()`
(`1 - score`). Read a new score through it too, never `getScore()` raw.
The test fakes set similarity the same way (`FakeVectorSearch`).

### Upgrading to standalone `ai_search`

`ai_search` split out of `drupal/ai` into its own drupal.org project;
the copy still bundled inside `drupal/ai` (`web/modules/contrib/ai/modules/ai_search`)
is deprecated (critical fixes only). The standalone 1.x line stays
compatible with `drupal/ai` 1.x (`requires: drupal/ai ^1.3`, `conflicts:
drupal/ai <1.3`) - no need to move `drupal/ai` itself to 2.x, which the
standalone 2.x line would require instead.

```bash
ddev composer require 'drupal/ai_search:^1.3@alpha'
rm -rf web/modules/contrib/ai/modules/ai_search
ddev drush cr
ddev drush updatedb -y
```

Two gotchas hit doing this 2026-09-27:

- The two `ai_search` copies share the machine name `ai_search`, which
  Composer's `conflicts` can't express (it's a subdirectory of another
  package, not a separate one) - deleting the old bundled copy is a
  manual step, same as the standalone project's own CI does.
- `ai_search` 1.3.0-alpha5 ships four `hook_update_N()`s (chunk-tracking
  columns, RAG access-control config, `max_pager_iterations`, and one
  specifically for "submodule collision" migrations) - `drush updatedb`
  is required, not just a cache rebuild.

If the vector collection table gets rebuilt from scratch after this
(for example, `drush search-api:clear` genuinely drops it), the
attribute columns (`scope`, `user`, etc.) only come back when the
index entity itself is re-saved - a plain reindex does not re-run
`updateFields()`:

```bash
ddev drush php:eval '\Drupal\search_api\Entity\Index::load("aim_vector_index")->save();'
ddev drush sapi-i aim_vector_index
```

Verify with `drush aim:status` and a real `drush aim:recall`/
`drush aim:consolidate --dry-run` afterward.

**Tuning vector search accuracy (HNSW):** MariaDB's defaults (`M=6`,
`mhnsw_ef_search=20`) missed 3-12% of the true nearest facts on a 5,000-row
test. aim ships `M=16` and `ef_search=100`, which matched the exact answer
on every test question at 1-6 ms. Plain-English version in
[README.md](README.md); measurements in
[ADR-0023](adr/resolved/0023-hnsw-tuning-and-thin-provider-shim.md).

| Setting | Where | Applies |
| --- | --- | --- |
| `mhnsw_ef_search` (100) | `search_api.server.aim_vector`, `backend_config.database_settings.mhnsw_ef_search` (the key the provider's 1.0.x head also uses) | Every query, set with `SET SESSION` on the connection that runs it. Change it any time. |
| `M` (16) | `search_api.server.aim_vector`, `backend_config.database_settings.m` (unset: the provider's default, 16) | A new collection only. Build-time. |

An existing table keeps the M it was built with. Check it, and rebuild
once if it is not 16 (seconds for thousands of rows, longer for millions,
and writes to the table may block meanwhile):

```bash
ddev drush sql:query "SHOW CREATE TABLE aim_fact_vectors" | tr '\\' '\n' | grep "VECTOR KEY"
ddev drush sql:query "ALTER TABLE aim_fact_vectors DROP INDEX embedding, ADD VECTOR INDEX embedding (embedding) M=16 DISTANCE=cosine"
```

To confirm a setting reaches the query connection, turn on MariaDB's
general log (`SET GLOBAL log_output='TABLE'; SET GLOBAL general_log=ON;`),
run `drush aim:recall`, and look in `mysql.general_log` for
`SET SESSION mhnsw_ef_search` and the `VEC_DISTANCE_COSINE` query on the
same `thread_id`. Turn the log off afterward.

**Rechecking accuracy** (when the table grows about tenfold, the embeddings
model or dimensions change, or the provider is upgraded). Build a skewed
test corpus, then compare the index to exact search:

1. Create throwaway accounts and give each a different number of synthetic
   user-scope facts with `aim_benchmark`'s
   `AimBenchmarkGenerator::generateBenchmarkFacts('user', $n, 'zzpar',
   [$uid])` (from `drush php:eval`; see
   [aim_benchmark's DEVELOPING.md](modules/aim_benchmark/DEVELOPING.md)),
   including one user holding 20% or more of all facts. Index them
   (`sapi-i`); synthetic facts skip the consolidation queue.
2. For about 30 stored vectors, set `@v` to the vector and compare, for
   each user and k of 5 and 20, `SELECT drupal_entity_id FROM aim_fact_vectors
   WHERE index_id='aim_vector_index' AND user=<uid> ORDER BY
   VEC_DISTANCE_COSINE(embedding, @v) LIMIT k` against the same query with
   `IGNORE INDEX (embedding)`, which is exact. Recall is the overlap over
   k. Repeat with `SET SESSION mhnsw_ef_search = <n>` for a few values.
3. Do this on a copy (`CREATE TABLE ... LIKE aim_fact_vectors` then `INSERT ...
   SELECT`) so index rebuilds and ef_search experiments never touch live
   data. `aim:benchmark-cleanup zzpar` and deleting the accounts removes
   the corpus.

**Stale vector rows self-heal:** a row in `aim_fact_vectors` whose fact no longer
exists (deleted directly, or a test leftover) logs a one-off "Could not
load the following items on index" warning the first time a query returns
it, then search_api deletes it (`delete_on_fail: TRUE` on the index).
`recall()` already skips such rows. Harmless; not worth a manual cleanup.

### Query-embedding cache

`Drupal\aim\EventSubscriber\AimEmbeddingCacheSubscriber` (registered in
`aim.services.yml`, tagged `event_subscriber`), keyed on (provider ID,
model ID, provider configuration, query text), in a dedicated
`cache.aim_embeddings` bin (DB-backed, no Redis on this site). Active
only for the duration of `AimMemoryManager::executeSearchQuery()` -
toggled on and off around `$query->execute()` - so index-time embeds are
never read from or written to it; `ai_search` gives query-time and
index-time embeds the same operation type and tag set otherwise, so this
is the only reliable way to tell them apart. Design and alternatives
considered in [ADR-0017](adr/resolved/0017-query-embedding-cache.md),
including why the fact's own already-indexed vector can't be reused
directly instead (blocked on `ai_vdb_provider_mariadb`, see "Upgrading to
standalone `ai_search`" above).

Also logs a hit/miss line and, on a miss, the provider call's own
duration - the embed-time vs. DB-search-time split, previously only
inferred from a benchmark run's one aggregate number. Verified live: two
identical `aim:recall` calls logged a miss then a hit with identical
results; the missed call's embed cost logged as 556ms on this site's
local Ollama, noticeably higher than the ~33-35ms aggregate a benchmark
run reports - worth knowing before treating that aggregate as a per-call
guarantee.

**Retrieval-latency benchmarking** (`aim:benchmark`/
`aim:benchmark-cleanup`, including `--bypass-cache` for this cache) moved
to the `aim_benchmark` submodule - see
[its DEVELOPING.md](modules/aim_benchmark/DEVELOPING.md).

### `aim:status` - database-side health checks

```bash
drush aim:status
```

Checks `config:status` can't do, because they're runtime DB state,
not config: vector index parity (live fact count vs. the collection's row
count), orphan vector rows (both read through the server's VDB provider,
`AimVectorStore::listItemIds()`, not the table, so they work on any
provider with Search API support), the collection table's build-time HNSW
`M` against the server's `m` and its `mhnsw_ef_search` (MariaDB only,
reported as not checked on another provider), and `aim.settings:recall_max_distance`
actually being set rather than silently using the in-code fallback, no
fact overdue for the expiry sweep, the `aim_consolidate` queue being drained
(oldest item under two hours, measured on the database queue only; other
backends report the count alone), an
informational count of untrusted facts, and every configured model still existing
with its provider (the AI module's chat, decision and embeddings defaults,
the vector server's `chat_model` and `embeddings_engine`, plus any activity that names its own: a retired model is otherwise found by
a failed call), and
model-call logging (passes when off, a site's choice; when on, fails if an
aim tag would not be recorded, replies are off or entries are kept under 90
days - see "Model-call logging"), and that each threshold in use was
measured on the model it now runs on (a warning, see "Changing a model"). Exits
1 if any check fails, 0 otherwise, warnings included - safe to use in a preflight script.
Covers the database-side items in "Upgrading an existing site" below, in
place of walking them by hand.

**MariaDB quirk found writing this:** `SHOW CREATE TABLE` drops a VECTOR
KEY's `M=`/`DISTANCE=` suffix under this site's own `sql_mode`
(`ANSI,TRADITIONAL`, Drupal's own mysql driver default) - present under
`ANSI` or `TRADITIONAL` alone, only the combination hides it (checked
2026-09-27). The HNSW check works around it by swapping the session to
`ANSI_QUOTES` alone (keeps the suffix, keeps double-quoted identifiers
so `{aim_fact_vectors}` substitution still parses) for that one query, restoring
the original mode straight after. Not filed upstream yet - MariaDB vector
support is new enough, and this quirk narrow enough (one specific
sql_mode combination, cosmetic only, the index itself still applies its
tuning), that it wasn't worth a TODO.md item on its own; revisit if it
turns out to affect anything beyond this diagnostic's own parsing.

---

## Developer API

### Memory services

`AimMemoryManager` (`aim.memory_manager`, aliased from its FQCN for
autowiring) and the services split out of it (table under "Plumbing
audit"), each aliased the same way. Key public methods:

- `AimRememberService::remember(string $text, ?string $scope, ?string $subject, ?string
  $source, ...): AimFact` - validated direct write. The
  created fact starts trusted when the current user may trust facts in
  its scope (`AimFactAccessControlHandler::canApprove()`), and the grounded check may
  then only demote it (see "Grounded check"); there is no `trusted`
  argument. The entity add form defaults the same way
  (`AimFact::getDefaultTrusted()`), and only a writer who may trust can
  change the checkbox. Callers check `create {scope} aim facts`
  themselves (`aim_remember`, the ingest form and Drush through
  `rememberBatch()`'s `$writer`).
- `AimRecallService::recall(string $text, ?string $scope, ..., bool
  $includeUntrusted = FALSE): array` - semantic query, restricted to
  trusted facts unless `$includeUntrusted` is TRUE (ADR-0065).
- `AimMemoryManager::allowedScopes(): array` - reads `entity_type.bundle.info`'s
  `getBundleInfo('aim_fact')`, i.e. installed `aim_scope` entities. Every
  scope-validation call site uses this - a new scope needs zero code
  changes.
- `AimMemoryManager::saveFact(AimFact $entity): void` - `validate()` then `save()`, throws
  `\InvalidArgumentException` on any violation (including a Guardrails
  rejection - Guardrails runs as a real entity validation `Constraint`
  on the `text` field, not a presave hook, so `ContentEntityForm`'s own
  `validateForm()` picks it up as an ordinary field error too).
- `AimMemoryManager::checkCreateAccess(string $scope, AccountInterface
  $account): AccessResultInterface` - wraps the access handler's
  `createAccess()`; `aim_tool` calls this before every Tool API/MCP write.
- `AimSettings::getCompareDistance()`/`getRecallMaxDistance()`
  - live `aim.settings` values. No setting in `AimSettings::REQUIRED_KEYS`
  has a default in code: a missing one throws, and `aim:status`'s
  "Required settings present" names it. `recall_max_distance` is
  applied only when a caller passes it to `recall()` as `$maxDistance`:
  `aim_tool`'s `aim_recall` and `aim_chatbot`'s recall-context subscriber
  do; `drush aim:recall`
  does with `--max-distance` and is raw otherwise.
- `AimSettings::getDefaultChatProvider(): ?array` - resolves the site-wide default via
  `AiProviderPluginManager`; `NULL` if none configured. `AimCommands`'
  `--provider`/`--model` options default to `NULL` and fall through to
  this, so they follow whatever the site default is.

### Exact values from `literals`

`literals` (a hard dependency) is the store for exact values (a phone
number, a URL) that must never be paraphrased. Memory stays aim's job;
literals is the value store behind it. They meet in two small places:

- **Tokens in fact text.** A fact may contain `[literal:key]` (the value) or
  `[literal:key:link]` (a Markdown link where the value has a safe one).
  `recall()` replaces them at read time as the *recalling* account, via
  `LiteralReader::replaceTokens()`: the value is never stored in the fact,
  and a viewer sees only what their own account may see. A fact naming a
  literal the viewer cannot read is withheld whole (a sentence with a hole
  misleads, and its presence would hint a restricted value exists);
  `aim.settings:show_redacted_facts` (Debugging section, default off)
  returns it with `LiteralReader::REDACTED` (`[redacted]`) instead.
  Replacement is one pass, so a resolved value is never scanned for further
  tokens. Use a token for a sentence that says something the literal does
  not; a fact that only points at a literal duplicates the literal's
  description. Not enforced.
- **Exact values in recall.** With `literals_finder` enabled and
  `aim.settings:recall_literals` on (Recall section of the settings form;
  `config/install` ships it on, but a site installed before 2026-11-16
  has no key, which reads as off: set it with `drush cset aim.settings
  recall_literals 1`, as aim ships no update hooks), the `aim_recall` tool also passes its query to
  `literals.lookup` as a question, as the calling account and under the
  finder's own thresholds, and returns a match (or each readable candidate
  of an ambiguous one) in a `literals` list beside `results`: key, value,
  label, kind, gist and `match` (`match` or `ambiguous`). So a chat model
  asking for a phone number calls recall and never chooses a second tool
  ([ADR-0061](adr/0061-how-aim-uses-literals.md)'s addendum: Site Agent's
  model never did). One decision-model call per recall, narrowed calls
  included: a literal is not always a site value (a per-user account
  page). "No relevant facts found." only when the finder was not asked; both
  asked and empty is "No relevant facts or exact values found.", and the
  `advice` output (warnings the caller must act on, see `aim_tool`'s
  CLAUDE.md) says each recall finds at most one exact value, so a question
  wanting several must recall each before saying one is not recorded (the
  finder chooses one, and two right answers split its score); a lookup
  that could not run (finder error, no model) keeps the facts, logs a
  warning (uid only) and `advice` says exact values could not be checked. The
  recall service (`aim.recall`, Drush `aim:recall`) does not ask the
  finder: only the tool does.
- **A lookup tool by key.** `aim_tool`'s `aim_literal` (offered nowhere
  by default: Site Agent, the demo chatbot and `aim_tool_oauth`'s MCP
  config dropped it; a site without the finder, or with
  `recall_literals` off, can add it: the finder needs a decision model,
  so on a chat-only site this is the route to exact values) and `literals_tool`'s
  `literals:lookup` (for sites running `literals` without aim) are thin
  wrappers over the one `literals.lookup` service, so they behave
  identically. The finder is optional; `aim` does not depend on it.

### Recall gap

`aim.settings:recall_gap` (0 = off) keeps only facts within that distance of
the best match, applied by the model-facing recall tools through
`getRecallGap()` and the `$gap` argument of `recall()`, never by
consolidation.

### Guardrails (`aim_write_guardrails` set)

`aim_max_length` (`input_length_limit`, 2000 chars) and `aim_no_markup`
(`regexp_guardrail`, blocks `<script>`-shaped markup), `stop_threshold:
1.0`. Neither calls `->chat()` - zero LLM cost. Wired via
`AimGuardrails` (`src/Plugin/Validation/Constraint/`), added to
`aim_fact`'s `text` field in `baseFieldDefinitions()`. Mirrors `drupal/
ai`'s own `GuardrailsEventSubscriber::applyPreGenerateGuardrails()` -
`PassResult` skipped, `StopResult` scores aggregated against the set's
stop threshold, `RewriteInputResult` replaces the text in place so later
guardrails see the rewrite. There's no public "apply this set to
arbitrary text" API in `drupal/ai`, so this is a deliberate copy of the
subscriber's logic, not an API call - re-check against the subscriber on
every `drupal/ai` update.

A `RewriteInputResult` guardrail's rewrite survives a `saveFact()` caller
(single entity, validate-then-save) but not the entity form
(`ContentEntityForm::submitForm()` rebuilds a fresh entity from raw form
input, independent of what `validateForm()` validated) - moot today since
both shipped guardrails are Stop-only, worth knowing before adding one
that rewrites.

### Grounded check (ADR-0037)

When a fact is written with the text it came from, a decision model is
asked whether that text states the fact, and the answer (a probability, 0
to 1) is stored on the fact as `grounding_score`. The source text is sent
to the model and never stored.

- **Where the source text comes from:** extraction (`aim:extract`, the
  ingest form's prose mode) passes the whole document;
  `remember(..., sourceText: ...)`; the MCP `aim_remember` tool's
  `source_text` input (supplied by the calling agent, so only as verbatim
  as that agent is), which the chat assistant uses too since ADR-0062
  (reading the chat history instead was dropped; that ADR's decision 3
  says when it returns). JSON and one-fact-per-line ingest have no source
  text and stay unchecked (`grounding_score` empty).
- **Consolidation merges** are checked too, with the two inputs as the
  passage (see `aim:consolidate`'s "Merge verification").
- **One call per write, not per fact.** `checkGrounding()` puts the
  candidates in one Decision call (per group, below) (`candidate_1` ... in the state, one
  strict Noul question each, `GROUNDING_QUESTION`). Extraction and an MCP
  batch check all their facts at once; each `remember()` then finds its
  score in the request cache. About 0.35 s on a hosted decision endpoint.
- **Chunking.** More candidates than
  `activities.grounding.max_questions` (default 16, the lowest cap
  measured on a hosted endpoint; raise it for a model that takes more) go in groups, one call each; a failed group
  leaves only its own scores empty.
- **Starting trust** (ADR-0065, `AimRememberService::trustValues()`): a fact starts trusted
  when its writer `canApprove()` (`administer aim` or
  the scope's trust permission) and untrusted otherwise, on every path.
  The writer is the current user: the signed-in user for chat and the
  ingest form, the `--uid` account for Drush, and for MCP the OAuth
  token's user with permissions narrowed to the token's scopes;
  `aim:remember` carries the trust permissions the user holds. A site that wants no review grants
  the trust permission alongside create; one that wants review grants
  create alone. A writer who `canApprove()` is the source of truth, by
  design (no four-eyes rule). The gap is wording, not the person: on chat,
  MCP and extraction a model writes the fact text, so a reviewer's trusted
  fact can be a paraphrase nobody read. That is the grounded check's job.
- **Modes** (`aim.settings:grounding_mode`, AIM settings > Models >
  Grounded check): `off` (the default; also for a site with no decision
  model, one that won't send source text to a model, or a provider
  outage); `record` stores the score and changes nothing else (try a new
  grounding model on real traffic this way); `demote` also saves a fact
  untrusted when it scores below `activities.grounding.threshold`
  (default 0.7) or the check fails to run (fail closed), otherwise the
  starting trust stands. The check never trusts a fact. It runs only with
  source text and a decision model in `activities.grounding`
  (`AimSettings::isGroundingOn()`): with no model nothing is checked or
  demoted. This site runs `demote`.
- **Checking reliability:** the Grounding column (sortable) and the
  "Grounding score below" filter on the facts list; an audit line per
  verdict (fact ID, score, cutoff, mode, no text); call time, tokens and the
  prompt and reply in `ai_log` (tag `aim_ground`); the eval set
  (`aim_benchmark`'s `decision-eval.php -- grounding`) after any model
  or wording change. The candidate and passage text are in the logged prompt
  (`ai_log`, ADR-0060).
- **Known calibration issue:** the strict question penalizes any dropped
  detail, so a clean-up that drops a junk word scores low (the old
  preflight canary's `ZZPREFLIGHT` token, 0.52-0.62). Narrower wordings did
  not fix it without passing real meaning-changing drops (ADR-0037
  addendum), so the preflight canary no longer carries a junk token.
- **A text edit clears the score** (ADR-0064 decision 4): the score
  belongs to the wording it was measured against, so the old revision
  keeps it and the new one starts unchecked, unless the same save sets a
  new score. Reverting to an old revision brings its score back.

### Fact revisions (ADR-0064)

`aim_fact` is revisionable (`aim_fact_revision`, no data tables), with
core's revision log fields. `AimHooks::applyRevisionPolicy()`, first in
`factPresave()`, decides for every write path:

- **Text unchanged** (trust, retire, expiry, the grounded check,
  consolidation, any other field): saved in place, and the current
  revision's author, time and log message are put back, so calling
  `setNewRevision()` or setting the log yourself has no effect.
- **Text changed**: a new revision. Author, time and log message you did
  not set become the current user, the request time and empty;
  `grounding_score` is cleared unless you changed it in the same save.
- **New fact**: its first revision's author is the writer (`uid`).
- **Saving a non-default revision** (core's revert form) is left to core.

Only `text`, `grounding_score` and the revision metadata live in the
revision table; Views, entity queries, Search API and `recall()` read the
base table or the default revision only. Nothing reads old revisions
except the revision pages (see "Admin UI"). Erasure must clear old
revisions too (BACKLOG's `aim:erase`).

### Dates and time

What aim does with dates today, in one place. The stance
([ADR-0057](adr/0057-dates-resolved-and-confirmed-before-write.md)): time
is data, not inference. End dates are collected at write time (a model may
only ask whether one is needed, the time check below) and acted on by rule;
nothing reasons about time at recall. No recency ranking,
decay or model-judged staleness
([ADR-0036](adr/resolved/0036-memory-algorithm-appraisal.md) has the
literature and what was parked).

- **Four timestamps on `aim_fact`.** `created` (when aim recorded it);
  `asserted` (optional, true since: `--asserted` on `aim:remember`);
  `expires` (optional, the day it stops being true); `retired` (set when
  it leaves recall, by consolidation, `aim:expire` or a reviewer).
- **Writing.** The remember tool's `text` description asks for a calendar
  date, never a relative one ("until Friday 16 October 2026"), in the text
  only when it differs from the save date or is the point of the fact.
  `expires` is a `YYYY-MM-DD` input on the tool, `aim:remember`
  (`--expires`) and JSON/batch entries: the last day the fact is true,
  inclusive, in the site timezone; a past date is refused, `open-ended`
  states there is no end.
- **Time check** (`time_check_mode`: `off` default, `flag`, `reject`; ADR-0057
  addendum). One decision question per candidate, "does candidate_N state or
  imply a date after which it stops being true?", on the grounded check's model
  (`AimGroundingChecker::checkTimeBound()`, batched into the grounding call
  when both run; cutoff `activities.grounding.time_threshold`, default 0.3).
  A yes with no `expires` (and not `open-ended`): `aim_remember` returns a
  retry error asking for one; the ingest form, `aim:extract` and Drush save
  it untrusted (`flag`) or refuse it (`reject`). A failed check changes
  nothing.
  Not built: the chat persona is not given today's date (so it cannot
  confirm "Friday" as a calendar date), and extraction does not resolve
  relative dates against the document's date (ADR-0057 points 1, 2, 4).
- **Expiry.** `aim:expire` retires every live fact past its `expires`
  (hourly crontab, `hook_cron` as the stopgap backup; see
  "`aim:consolidate`" above). The fact form sets it as a plain date
  (`AimFactForm`'s `expires_day`, through `AimRememberService::
  parseExpires()`), not core's date-and-time widget, so a day means the
  same as on every other write path; a past day is refused unless it is
  the one already saved. `asserted` is the same kind of day ("True
  since", `asserted_day`, the first second of the day through
  `parseDayStart()`), refused after today or after Expires, and written
  only when changed, so a time of day a tool set survives an untouched
  save.
- **Consolidation.** Facts with different `expires` are never compared,
  so a temporary fact is not merged into a lasting one; a merge carries
  `expires` and the candidate's `asserted` (see "`aim:consolidate`").
- **Recall.** `aim_recall` returns each fact's `date` and `date_kind`:
  `true_since` (from `asserted`) or `recorded` (from `created`), so the
  reading model can word an old fact as "as of" rather than as current,
  and its `expires` (the last day, site timezone), so a temporary fact
  reads as temporary.
  No `since`/`until` filters yet
  ([ADR-0046](adr/0046-core-cutoff-time-axis-and-shared-gist-finder.md)
  piece 2, parked); a non-vector listing by date is
  [ADR-0032](adr/0032-dated-category-listing-for-quick-notes.md).

### Scope/bundle model

`aim_fact`'s bundle key field is named `scope`, deliberately not `type` -
core has no single convention here (node uses `type`, media uses
`bundle`, comment uses `comment_type`, taxonomy_term uses `vid`), so
`scope` is a legitimate domain-specific choice like the others. Bundles
are real `aim_scope` config entities (`bundle_entity_type` on `AimFact`'s
`#[ContentEntityType]` attribute) - `getBundleInfo('aim_fact')` derives
automatically, no `hook_entity_bundle_info()` needed.

**Scopes are config on core plugins (ADR-0063)**, the way `literals`
ships resolvers and literal types. `aim` ships the five scopes in
`config/install` (`aim.aim_scope.{site,role,user,case,entity}.yml`) and
the four plugins in `src/Plugin/AimScopeType/` (`role`, `user`, `case`,
`entity`; site has `plugin: null`). Each scope has:

- `status` - a disabled scope takes no new facts (forbidden in
  `AimFactAccessControlHandler::checkCreateAccess()`, admins included)
  and is left out of `AimMemoryManager::allowedScopes()`, so tools,
  forms and the scope guide never offer it. `AimScopeForm` refuses to
  disable a scope that has facts; `AimScopeDeleteForm` refuses to delete
  one.
- `description` - the "which scope when" wording models read
  (`aim_tool`'s `AimScopeGuide`), editable on the scope form.
- `weight` - the order everything lists scopes in (`allowedScopes()`
  sorts with `ConfigEntityBase::sort()`; config entity queries can't
  sort on two keys). Set by dragging rows at `/admin/config/aim/scopes`.
- `plugin` and `settings` - the plugin gets the scope's settings as its
  configuration (`AimScopeTypePluginManager::getTypePlugin()`), so two
  scopes sharing a plugin behave per their own settings.

Plugin fields (`getBaseFieldDefinitions()`, ADR-0028 piece 1) are merged
for every plugin in code, so the entity plugin's `target_type`/
`target_id` exist on every site, unused unless an entity scope is used.
A plugin in another module must `->setProvider()` its own module on each
field and install the storage in its `hook_install()`.

**Fact forms show only their scope's subject fields.** `subject`, `user`
and every plugin's own fields (`AimScopeTypePluginManager::
getSubjectFieldNames()`) are on every fact, so
`AimHooks::entityFormDisplayAlter()` (core's
`hook_entity_form_display_alter()`) removes them all from the fact form,
and the scope's plugin puts back what it uses (`alterFormDisplay()`):
role the `subject` as a role select (`aim_role_select` widget), user the
`user` reference (or `subject` without `requires_account`), case the
`subject`, entity `target_type`/`target_id`, site nothing. It runs at
form build time, so no form display config is stored and a new scope
needs none. On the edit form `AimFactForm` makes them read-only: a fact
about someone or something else is a new fact (ADR-0064). The
`AimScopeSubject` constraint (entity-level, on `aim_fact`) runs the
plugin's `validateSubject()` on a new fact, or a saved one whose subject
fields changed, so a fact whose role or target was deleted later still
saves. The role plugin refuses a role the site doesn't have, the entity
plugin a missing target or one that doesn't exist.

`links.field_ui_base_route` is deliberately unset - `bundle_entity_type`
and Field UI's "Manage fields" tab are independently gated, and leaving
this off keeps per-bundle fields entirely off the table. This matters
because dedicated per-field tables are exactly what breaks the next
point.

**Don't move `subject`/`user` into per-bundle fields
(`bundleFieldDefinitions()`).** Tried and reverted: it broke
`ai_vdb_provider_mariadb`'s `AiVdbProviderClientBase::isMultiple()`
(assumes every field is a base field, throws `Table
'aim_fact_vectors__subject' doesn't exist`) and core's `EntityViewsData`
(degrades the Views columns to `Broken` handlers). Both are patchable in
isolation, but the pattern - "every contrib/core integration point that
assumes all fields are base fields" - generalizes badly for a module
headed to drupal.org. Both fields stay always-present base fields, unused
on bundles that don't need them. Don't re-attempt without a concrete
reason beyond schema tidiness.

This is a lesson about *bundle* fields specifically, not about which
module may declare a base field - confirmed the hard way when ADR-0027
first over-applied it, concluding `target_type`/`target_id` "has to
live in core `aim`" for the same reason. [ADR-0028](adr/resolved/0028-scope-type-plugin.md)
corrected that: `isMultiple()` and `EntityViewsData` both key off
`EntityFieldManager::getFieldStorageDefinitions()`, which merges a base
field declared via another module's `hook_entity_base_field_info()`
indistinguishably from one declared in the entity's own class - neither
bug is about declaring-module, only about bundle-conditionality. A
scope type's own base fields (e.g. the entity plugin's
`target_type`/`target_id`) now live with the plugin that declares them
(`AimScopeTypeInterface::getBaseFieldDefinitions()`), merged generically
by `AimHooks::entityBaseFieldInfo()`.

`AimScope` deletion refuses if any `aim_fact` of that scope still exists
(`AimScopeDeleteForm`, same precedent as core's `NodeTypeDeleteConfirm`).

### Vector search

Server `aim_vector` (backend `search_api_ai_search`, VDB provider
`mariadb`), index `aim_vector_index` over `entity:aim_fact`, collection
table `aim_fact_vectors` (older ADRs: `aim_facts`; a real MariaDB 11.7+
HNSW `VECTOR INDEX`, not a brute-force scan). `text` indexed as `main_content`; `scope`/`subject`/
`user`/`trusted` as `attributes` (`user` as an
`integer`, `NULL` for every scope but user; older ADRs: `subject_uid`;
`trusted` as a `boolean`,
BTREE-indexed on the collection table same as `user`, since
`recall()` filters on it by default - see ADR-0065; the provider indexes
every attribute column).

**Only fields recall filters on are attributes.** ai_search writes each
attribute into its own column of the collection table, and the MariaDB
provider maps every Search API string to `VARCHAR(255)`, so a longer value
fails the row under strict mode: the fact saves but never indexes, and
never comes back from recall (the only sign is a Search API indexing
error). `source` (free text up to 2048 characters) stays a Search API
field but is `ignore` in `ai_search.index.aim_vector_index`: recall reads
it from the entity, not the vector row. A site installed before this
keeps an unused `source` column and `idx_source` index; new rows leave it
`NULL`, and it can be dropped by hand. `AimVectorIndexSourceTest` covers
it on the real provider.

**`index_directly`:** on in the shipped config, so a saved fact is
searchable on the next question ("tell it something, then ask about it").
Search API embeds the request's facts after the response, so a visitor
does not wait: about 70 ms per fact with local Ollama (measured
2026-09-26), about 0.7 s on OpenAI `text-embedding-3-small` (2026-11-24).
A bulk ingest only keeps that PHP worker busy for longer. A site with
heavy bulk writes on hosted embeddings can clear "Index items
immediately" on the index form; the tracker, cron, `drush sapi-i` and the
consolidation worker's `reindex()` then do the indexing
([ADR-0015](adr/resolved/0015-immediate-consolidation-considered-deferred.md)'s
addenda).

**What ties recall to MariaDB and one embeddings model:** `aim.info.yml`
and `composer.json` hard-depend on `ai_vdb_provider_mariadb`, and
`search_api.server.aim_vector` names the `mariadb` provider (its model is
left empty, at 0 dimensions, for the site to set; the demo recipe's
`aimUseDefaultModels` does it). `compare_distance`, `recall_max_distance`
and `recall_gap` are tuned to `nomic-embed-text`'s distances on MariaDB's
cosine metric, so another embeddings model or backend needs them
re-tuned. Recall and consolidation otherwise go through Search API, on
one condition: `AimMemoryManager::distance()` assumes `ai_search`'s score
contract with a cosine metric (score = similarity, distance = 1 - score).
Provider 1.0.2 returns 1/(1+d) for Euclidean, so a Euclidean server would
need the conversion to follow the metric; other providers' (pgvector,
Milvus) scores are unchecked. Nothing assumes the collection is a table:
the parity and orphan checks list it and `aim_uninstall()` drops it
through the server's VDB provider (`AimVectorStore`). The only MariaDB SQL
left is tuning, run only when the server's provider is `mariadb`:
`AimStatusChecker::checkHnswTuning()` (reports "not checked" elsewhere).
The BTREE pre-filtering of ADR-0018 is the MariaDB provider's own since
1.0.3; another backend needs its own answer, if it post-filters. A second backend is in BACKLOG.md.

**Gotchas:**

- Per-field indexing role (main content vs. attribute) lives in
  `ai_search.index.<index_id>` simple config, not the index entity -
  skip a field there and it's silently ignored at embedding time.
- The collection table only gets its attribute columns on index
  *update*, not *create* - a freshly created index entity needs a second
  `->save()` (`aim.install`'s `hook_install()` does this automatically).
  Re-saving an index whose table already exists is safe: the provider
  creates the collection with `CREATE TABLE IF NOT EXISTS` (1.0.2), so a
  stale table no longer needs a `DROP TABLE`.
- `drush search-api:clear aim_vector_index` can drop and reprovision
  `aim_fact_vectors` down to just the base columns, silently losing `scope`/
  `subject`/`text` - the next `search-api:index` then fails
  `Unknown column 'scope'`. Fix is the same index entity `->save()`
  above, not running `search-api:clear` again. After a `DROP TABLE`-and-
  reindex cycle, reindex directly and skip `search-api:clear` entirely.

- `AimMemoryManager::reindex()` (used by `aim:extract --index` and
  the consolidation worker) clears the items it indexes from
  Search API's post-request queue. With `index_directly` on, a fact saved
  earlier in the same request is also queued for indexing at the end of it;
  that second pass used to delete the fact's vector row and insert nothing
  (ai_search's chunk slicing starts at `processed_chunks`, which the first
  pass left equal to `total_chunks`), while the tracker still said indexed,
  so `search-api:index` reported "up to date" and only `aim:status` parity
  showed the gap. Found and fixed 2026-10-15.
- The index uses ai_search's `ai_search_tracker`, not Search API's
  `default`: only it zeroes `processed_chunks` when a fact changes. Under
  `default`, every later save of an indexed fact (an edit, a trust toggle:
  `trusted` is an indexed field) deleted its vector row and inserted
  nothing, the same symptom as above (found 2026-11-14, five user facts and
  one role fact lost). ai_search ships no config schema for the tracker's
  settings, so saving the index logs a "missing schema" warning; harmless.
  If parity fails anyway:
  `drush search-api:reset-tracker aim_vector_index` then
  `drush search-api:index aim_vector_index` (the reset also zeroes
  `processed_chunks`). Upstream status in TODO.md/BACKLOG.md.

### `checkViewAccess()` and skipping access on recall

`AimMemoryManager::executeSearchQuery()` and `recall()` take
`bool $accessCheck = TRUE`, the same idiom as core's entity query
`accessCheck()`. FALSE sets `search_api_bypass_access`. Three callers
pass it: `drush aim:recall`, `aim:benchmark`,
and consolidation's neighbor search. A Drush caller has no viewer to check
access for and already holds raw DB credentials, so the check is no real
boundary there; consolidation must compare against every fact in the
scope, whoever triggered it, and returns nothing to a viewer. No account
switching (see [ADR-0006](adr/resolved/0006-agent-native-write-path.md)'s
addenda: uid 1 has no core guarantee of existing or holding any role).

Everyone else (Tool API/MCP, the chatbot, any web request) runs the query
as the current account, so `AimFactAccessControlHandler`'s per-scope
permission applies per result. Being anonymous is not a reason to bypass:
an anonymous web or MCP caller gets only what anonymous may view. So the
chatbot recalls nothing for a visitor whose role lacks
`view site aim facts`, and a caller with only `recall aim facts` cannot
recall their own `scope=user` facts via `aim_recall` without
`view user aim facts`.

### User-scope role visibility

`AimScopeUser` (`src/Plugin/AimScopeType/AimScopeUser.php`) widens the
flat `view user aim facts` permission with the user scope's own settings,
edited on its scope form (`/admin/config/aim/scopes/user/edit`):
`role_visibility` (viewer role => subject roles it may see, a checkbox
grid) and `shared_role_fallback` (default on: viewer and subject share a
real role, `authenticated` excluded). Only ever allowed or neutral, ORed
against the flat permission. Case-scope access control is unbuilt.

---

## AI provider configuration

Not one "AI" - three different cost profiles:

| Step | Needs | Cost |
| --- | --- | --- |
| Discovery, extraction, conflict/merge decisions, Recipe generation | Reasoning-grade LLM | Expensive |
| Consolidation - identical text (every other compared pair is a model call, above) | String compare only | Free |
| Embedding generation (every write and query) | Small embedding model | Cheap, local-friendly (Ollama) |

Site-wide default chat provider/model live in `ai.settings`
(`default_providers.chat`) - `AimCommands`' `--provider`/`--model`
options, `ai_assistant_api.ai_assistant.aim_assistant`'s
`llm_provider: '__default__'`, and `search_api.server.aim_vector`'s
`backend_config.chat_model` (chunk token-sizing only, no `->chat()` call
- cost-neutral either way) all follow it. `embeddings_engine` has no
`__default__` equivalent - it's a plain provider/model ID on
`search_api.server.aim_vector`'s `backend_config`, needs a manual update
on any embeddings swap. Anthropic has no embeddings API - never point
`embeddings_engine` at it.

**Caveat when swapping a decision model:** the activities in
`aim.settings:activities` name their own provider and model, but the
literals finder does not - it reads the AI module's default for the
`decision` operation type (`ai.settings:default_providers.decision`,
`LiteralChooser`). Changing a model in one place leaves the other on the old
ID; the finder then fails with the provider's "unknown model" error on
every lookup. `literals.lookup` reports that as `unavailable`, not "none"
(checked 2026-11-16): `aim_literal` says the lookup could not run, and
`aim_recall` returns the facts with "exact values could not be checked",
so no value is ever found, though none is claimed missing. After any decision-model swap,
update both, set `moderation` and `text_classification` defaults too so no
default names a retired model, and check with `drush literals:eval`. (A
finder-level provider/model setting would remove this trap; not built.)

**Local Ollama** (`ai_provider_ollama`): points at the *host's* Ollama
install (`http://host.docker.internal:11434`), not a container-local one
- don't run a second Ollama daemon in its own DDEV addon container
alongside this, it won't share the host's model cache. Host-side
prerequisite: `OLLAMA_HOST=0.0.0.0:11434` on the host's Ollama service
(Ollama defaults to `127.0.0.1`-only, unreachable from the DDEV network).

A Claude Pro/Max subscription cannot power an unattended `drupal/ai`
provider (Anthropic prohibits subscription OAuth for third-party
integrations) - needs a real Console API key, or stays on Ollama.

**Running a local model service on a small machine** (Ollama for
embeddings; local decision models are parked): the memory-cap and
systemd settings that worked on the 14 GB dev laptop are in
[ADR-0021](adr/0021-jev-typed-decision-provider.md).

**Gotchas:**

- Anthropic's structured-output mode requires `additionalProperties:
  false` on *every* object level of a JSON schema (already handled in
  `extractFacts()`/`classifyPair()`).
- Test provider behavior through Drupal's `ai.provider` service, not a
  direct third-party API call with an extracted key - the two paths can
  give contradictory answers (a direct amazee.ai `/v1/models` call once
  gave a misleading 401 while the real `$provider->embeddings(...)` call
  worked with the same key).
- An embeddings provider/model swap invalidates every existing vector
  (different embedding space, possibly different dimension) - full
  reindex required, not incremental. See "Setting up vector search"
  below.

---

### Changing a model

A threshold measured on one model means something else on another, and
nothing fails when a model is swapped. `aim.settings:tuned_for` records the
model each of the five was measured on (`compare_distance`,
`recall_max_distance`, `verifier_threshold`, `grounding_threshold`,
`time_threshold`), and `aim:status` warns (`AimTunedModelsCheck`) when one in
use now runs on another model, or has no record. The distances follow the
vector server's embeddings engine, the rest their activity's decision model.

After a swap, re-measure (`aim_benchmark`'s `decision-eval.php` for the three
decision thresholds, your own questions through `drush aim:recall` for the
distances), then either change the value on the settings form, which records
the model in use, or, if it still holds, record that:

```bash
drush cset aim.settings tuned_for.recall_max_distance text-embedding-3-small
```

A recipe that sets a threshold sets its `tuned_for` too. `recall_gap` has no
record of its own: measure it with `recall_max_distance`. The literals
finder's and the chat gate's thresholds are not covered. A matching ID is not
proof either: a provider can serve a newer model under an old name, so re-run
the sets now and then.

---

## Submodules

Chatbot integration, Tool API + MCP exposure, and MCP OAuth setup are
each documented in their own submodule now:

- [aim_chatbot/DEVELOPING.md](modules/aim_chatbot/DEVELOPING.md) - `ai_agents`
  FunctionCall tools, the demo assistant/chat block, deepchat gotchas.
- [aim_tool/DEVELOPING.md](modules/aim_tool/DEVELOPING.md) - Tool API
  plugins, `mcp_server_tool_bridge` exposure and version constraints.
- [aim_tool_oauth/DEVELOPING.md](modules/aim_tool_oauth/DEVELOPING.md) -
  the full MCP OAuth setup runbook (dependency chain, composer gotcha,
  key generation, HTTPS exposure via Tailscale Funnel).

---

## Upgrading an existing site

`config/install` does not re-run on an installed module and aim ships
no update hooks (all removed 2026-11-02 for a reinstall;
a site older than that must reinstall). The steps below are what a site installed before
2026-09-26 needed by hand, kept for reference. Fresh installs get all of it
from config and the shim.

1. **Retired facts out of the index**
   ([ADR-0022](adr/resolved/0022-exclude-retired-facts-from-vector-index.md)): add the
   `aim_exclude_retired` processor to `aim_vector_index`, then purge the
   retired rows already indexed (the snippet under "Enabling the processor
   on an existing site" in "Vector search").
2. **`user` as an indexed attribute** (field renamed from `subject_uid`
   2026-09-28; the ADR title and file name still
   say `subject_uid`)
   ([ADR-0018](adr/resolved/0018-index-subject-uid-with-btree.md)): add an `integer`
   field `user` (datasource `entity:aim_fact`, property path
   `user`) to `search_api.index.aim_vector_index`, and
   `indexing_options.user: attributes` to
   `ai_search.index.aim_vector_index`. Saving the index adds the column
   and its BTREE index (both the provider's). Then `ddev drush sapi-r aim_vector_index
   && ddev drush sapi-i aim_vector_index`. This must happen before the code
   that filters on it runs: old rows have `NULL` until reindexed.
3. **Provider 1.0.2 or later**: scores became similarity there, and aim
   reads them as such (see "Scores are similarity, aim's settings are
   distance"). On 1.0.1 every threshold would be inverted.
4. **HNSW tuning** ([ADR-0023](adr/resolved/0023-hnsw-tuning-and-thin-provider-shim.md)):
   add `mhnsw_ef_search: 100` to the server's `database_settings`, and
   rebuild the vector index once at `M=16` (the `ALTER TABLE` under "Tuning
   vector search accuracy").
5. **`grounding_score` field** (ADR-0037, 2026-10-11): install its storage,
   then save the AIM settings form once (adds `activities.grounding` and
   `grounding_mode`) and re-import `views.view.aim_facts` for the column and
   filter:

   ```bash
   ddev drush php:eval '$d = \Drupal::service("entity_field.manager")->getFieldStorageDefinitions("aim_fact")["grounding_score"]; \Drupal::entityDefinitionUpdateManager()->installFieldStorageDefinition("grounding_score", "aim_fact", "aim", $d);'
   ```

6. **Per-site choice, not a default:** `recall_max_distance` recalibrated
   to your dataset (ADR-0019).
7. Run `drush aim:status` to confirm steps 1-4 above actually took (it
   checks index parity, orphan rows and HNSW tuning
   directly against the DB), then export the config and confirm `ddev
   drush config:status` reports no differences.

---

## Setting up vector search (fresh install, or after a provider change)

`config/install` ships the *structure* of the vector search server/index
(field mappings, backend wiring, collection-table schema) but names no
model: `chat_model` and `embeddings_engine` ship empty (dimensions 0).
The `aimUseDefaultModels` config action fills them from the AI module's
defaults (`/admin/config/ai/settings`): the embeddings engine at the
model's real vector size (`embeddingsVectorSize()`, a real call), and the
chat model. It fills empty values only, then re-saves the index so the
collection table is made at that size. Two callers:

- A recipe that imports aim's config
  (`search_api.server.aim_vector: { aimUseDefaultModels: [] }`). List it
  ahead of any action that saves the index, and set the defaults before
  applying: with no embeddings default the recipe stops with a message
  saying so.
- `aim_install()` on a plain `drush en aim` (not in a config sync or
  recipe), through the config action manager. With no embeddings default
  set it logs a warning and leaves the server empty; set the default, then
  run this runbook.

drupal/ai's own `setupVdbServerWithDefaults` only
  creates a server, and refuses one that exists with other values, which
  aim's import always has.

Run the steps below to change provider later, or after an install that had
no default set, or whenever `drush aim:recall` starts erroring on the
embeddings call:

1. **Enable and configure a real AI provider module** for chat and
   embeddings (`ai_provider_anthropic`/`amazeeio`/`ollama` - Ollama is
   the only local/sovereign option). Anthropic has no embeddings API.
2. **Store the provider's API key as a `key` entity** (Configuration >
   System > Keys, or `drush key:`).
3. **Check available models through Drupal's own provider service**, not
   the third-party API directly (see "Test provider behavior through
   Drupal's `ai.provider` service" above):

   ```bash
   drush php:eval "print_r(\Drupal::service('ai.provider')->createInstance('<provider_id>')->getConfiguredModels('chat'));"
   ```

   Swap `'chat'` for `'embeddings'` for the embeddings side.
4. **Point `search_api.server.aim_vector`'s `backend_config` at the real
   IDs** (`<provider_id>__<model_id>` form):

   ```bash
   drush config:set search_api.server.aim_vector backend_config.chat_model '<provider>__<model>'
   drush config:set search_api.server.aim_vector backend_config.embeddings_engine '<provider>__<model>'
   ```

5. **If the new embeddings model's dimension differs from the current
   one**, verify with a real call (`$provider->embeddings(new
   EmbeddingsInput('test'), '<model>', [])`, count the array), update
   `embeddings_engine_configuration.dimensions`, and `DROP TABLE
   aim_fact_vectors` before step 6 - `VECTOR` columns are fixed-width.
6. **Re-save the index entity** to force the collection table's
   attribute columns to exist (see "Vector search" above):

   ```bash
   drush php:eval "\Drupal::entityTypeManager()->getStorage('search_api_index')->load('aim_vector_index')->save();"
   ```

   Re-saving is safe on an existing table too: the provider creates the
   collection with `CREATE TABLE IF NOT EXISTS` (1.0.2 or later).
7. **Reindex every fact, not incrementally** - a provider/model change
   means every existing vector is in the old embedding space. If step 5
   dropped/rebuilt `aim_fact_vectors`, the table is already empty - reindex
   directly and skip `search-api:clear` (it reprovisions the table down
   to base columns, dropping `scope`/`source`/`subject`/`text` again; see
   "Vector search" above for the 2026-09-28 rename to `aim_fact_vectors`).
   If
   no dimension change happened, `search-api:clear` is safe first:

   ```bash
   drush search-api:index aim_vector_index
   ```

8. **Verify**: `drush aim:recall "<something you know is in there>"`
   should return sane, correctly-ranked results.

None of this touches `aim_fact` itself. Steps 5-7 cost real
embedding-API credit (one call per fact/chunk) and scale with fact
count - trivial at PoC scale, a real line item at volume.

---

## Plumbing audit (2026-10-15, first pass)

What aim's custom code does that Drupal AI contrib could do instead,
checked against the installed `ai`, `ai_search`, `ai_logging`, `ai_eval`
(Composer-present, not enabled) and `ai_observability`. Prompted by George
Kastanis's measure that about a fifth of his own code was plumbing. Verdict
is keep (memory rules or no contrib equivalent), thin (already an adapter),
or look (a real candidate, not yet decided). Only read, nothing replaced.

| Piece | Verdict | Why |
| --- | --- | --- |
| `AimMemoryManager` remember/recall/consolidate | keep | The memory rules; split planned (TODO.md/BACKLOG.md), no contrib equivalent |
| `AimCallLogSubscriber` | thin | Adds run ID and duration to `ai_logging` rows; `ai_logging` has neither |
| `AimEmbeddingCacheSubscriber` | keep | No query-embedding cache found in `ai` or `ai_search` (ADR-0017) |
| `ExcludeRetired` processor | keep | Aim-specific Search API rule |
| `AimStatusChecker`, status page | keep | Checks aim's DB state; `ai_observability` is OTel traces, not this |
| Grounded check, merge verifier (`checkGrounding`, `verifyMerge`) | keep | Read the runner: Decision guardrails filter the input or output of a Decision call (stop with a score). Our checks are Decision calls whose answers aim acts on, so they are not guardrails. Guardrails could instead be attached to those calls |
| `ActivityBackendInterface`, `ChatBackend`, `DecisionBackend` | keep | `DecisionBackend` wraps the core Decision operation; `ChatBackend` is the fallback for models that are not decision models (sovereignty, ADR-0004) |
| Redaction (not built) | contrib helps | `RegexpGuardrail` already supports Decision calls but only stops; a redacting guardrail would extend that pattern, so the pattern-PII piece of TODO.md/BACKLOG.md's redaction item is the small upstream contribution |
| `aim_benchmark` decision-eval scripts and JSON sets | look, partial | `ai_eval` has dataset sources, a binary groundedness judge, judge validation, agreement stats and confidence intervals. Its graders judge agent responses through chat, not typed Decision calls, so the runner stays; the stats and judge validation are worth borrowing |
| `AimIngestForm` | keep | Extraction into facts; contrib chunking is for indexing, not extraction |
| `AimSettingsForm` (450 lines) | look | Mostly `ai_provider_configuration` elements and thresholds; not read line by line |
| `aim_tool_oauth` | keep, gap fixed | Tried `agent_access` 1.0.0-alpha2 on a scratch DDEV copy (2026-10-15, scripted OAuth 2.1 PKCE client, not Claude itself). It does not replace our scopes: it ships only `drupal:mcp:connect` and `drupal:content:read` plus two read-only entity tools, nothing for aim. A permission-granularity scope puts exactly its one permission on the token, so with connect-only `aim_recall` is denied and `aim:recall`/`aim:remember` are still needed. Two findings hit our scopes too: (1) `aim:remember` carries only `remember aim facts`, so a non-admin's `aim_remember` fails with "No permission to create user-scope facts" (the per-scope `create {scope} aim facts` is not on the token); (2) permission-granularity scopes drop the user's real roles from the token, so the user-scope role-visibility matrix returns nothing for every non-admin. A role-granularity scope (token roles = that role) fixed both in the test: alice saw her own and a peer's fact, a manager saw staff facts via the matrix, `remember` worked, and users outside the role could not get a session. Also seen: a permission scope appeared to grant `access mcp server` to a user whose role lacks it; re-tested on the live site 2026-10-15 with `aim_tool_oauth` scopes and it does not: the effective permission is the scope's permission AND the user's own, so scopes narrow and never escalate; `entity_list` returns per-entity-checked rows but leaks total counts for `aim_fact`, `ai_log`, `consumer`, `oauth2_token`. `agent_access` is pre-release and not under the security advisory policy; accepted as fine for now. The per-tool scope requirement we set on `aim_recall`/`aim_remember` was not enforced under 1.0.0-alpha1: `mcp_server_oauth` matched tools as `<base>.<id>` but the bridge names them `tool_api__<id>`. Fixed upstream (#3604047), released in 1.0.0-alpha2. Both findings fixed 2026-12-08 by the `aim` granularity, so no role scope is needed (see its DEVELOPING.md, "What a token can do") |
| `aim_tool` / `aim_chatbot` | not audited | Next: Tool API permission declarations (TODO.md/BACKLOG.md "aim_tool: declare permissions") |

Result so far: the Decision-API rows turned out to be keep, so the real
candidates are `aim_tool_oauth` (against `agent_access`), the settings form,
and borrowing `ai_eval`'s judge statistics. Not much plumbing; the larger
size win is the `AimMemoryManager` split.

`AimMemoryManager` split (2026-10-15, 2,490 to about 600 lines), one
service per job, each `Aim*` named:

| Service | ID | Holds |
| --- | --- | --- |
| `AimMemoryManager` | `aim.memory_manager` | Loading, saving, guardrails, access, account lookup, `executeSearchQuery()`, expiry sweep |
| `AimRememberService` | `aim.remember` | `remember`, `ingestText`, `rememberBatch`, `extractFacts`, `createFactsFromCandidates`, field parsing |
| `AimRecallService` | `aim.recall` | `recall`, `formatFactLine` |
| `AimConsolidationService` | `aim.consolidation` | The sweep, per-fact path, neighbor search, classify, verify, merge |
| `AimGroundingChecker` | `aim.grounding_checker` | The grounded check (ADR-0037) |
| `AimSettings` | `aim.settings_reader` | Thresholds, per-activity models, grounding mode and cutoff |

The new services depend on the manager, never the reverse, so the manager
has no delegators: callers use the service they need directly (settings
readers take `AimSettings`, the grounded check takes `AimGroundingChecker`).

## Running the tests

Kernel tests need a database that is not the site's own. Create it once
(`ddev exec "mysql -uroot -proot -e 'CREATE DATABASE IF NOT EXISTS phpunit; GRANT ALL ON phpunit.* TO db@\"%\"'"`),
then:

```bash
ddev exec "cd /var/www/html && SIMPLETEST_DB='mysql://db:db@db/phpunit' SIMPLETEST_BASE_URL=http://web vendor/bin/phpunit -c web/core/phpunit.xml.dist web/modules/custom/aim/tests web/modules/custom/aim/modules"
```

A model-backed step is faked with `FakeDecisionBackend`; no test calls a
provider. An entity access handler caches per entity and account, so a test
that changes settings between two `access()` calls resets it first.

## Logging

Channel `aim` (service `logger.channel.aim`). Three tiers:

- Standard, always on: warnings and errors only (guardrail/validation
  rejections in `remember()` and `createFactsFromCandidates()`, `BLOCKED`
  consolidation merges, the queue worker's suspend cause).
- `aim.settings:log_audit` (info): writes, consolidation decisions,
  trust/untrust/retire/unretire actions.
- `aim.settings:log_verbose` (debug): recall, embedding cache, extraction.
- `aim.settings:log_query_text` (debug, needs `log_verbose`): adds the
  recall query text, for diagnosing poor or empty matches (its embedding
  call is untagged, so `ai_logging` never records it). Off by default. It
  also adds the question of each literals finder lookup. Tagged model calls
  have their full text in `ai_log` instead (see "Model-call logging").

Gate info/debug calls through `AimMemoryManager::logAudit()` /
`logVerbose()`; the embedding cache subscriber reads `log_verbose` itself
(the manager depends on it, so it cannot depend back). Do not put fact text
or recall query text on this channel outside `log_query_text` (guardrail
violation messages can quote it, and watchdog is not pruned like `ai_log`):
IDs, scope, uid, subject, decision, score, auto-versus-model,
provider and model ID only. Consolidation logging lives in the single
helper `logConsolidation()`, so reworking `decideAndApply()` doesn't
disturb it.

Reading the log: `drush watchdog:show --type=aim`, or
`/admin/reports/dblog` filtered by type `aim`. Each entry is one line of
IDs and metadata, so join to the fact via `aim_fact` ID. `log_query_text`
entries persist in watchdog (and any syslog or external aggregator)
after the setting is turned off: delete them with `drush watchdog:delete
--type=aim` if the queries were sensitive.

Constructor note: `AimMemoryManager` takes the logger as its last argument, and
action plugins now take the memory manager and current user (all built
via the container, so only a hand-constructed instance is affected).

---

## Admin UI

- `/admin/content/aim-facts` (View `views.view.aim_facts`, gated
  `administer aim`) - table of every fact, "still live" for an
  empty `retired`, `uid` ("Authored by") and `subject`/`user`
  ("about") both shown, `trusted` shown with a Trusted filter - this is
  the review queue (ADR-0065), not a bespoke UI. Per-row
  View/Edit/Delete dropbutton; bulk Trust/Untrust, Retire/Un-retire and
  Delete. Only `administer aim` reaches it; reviewers have their own page:
- `/aim/review` (View `views.view.aim_review`, gated `review aim facts`,
  linked in the user account menu) - facts waiting for review, oldest
  first, or the trusted ones (Show filter), with bulk Trust, Untrust
  and Retire. Retired facts are left out. Views does not check access per row, so
  the `aim_reviewable_scope` filter limits it to scopes where the user has
  both `view` and `trust` (`canReview()`); **keep that filter on any copy
  of the view**. Facts a user sees only through role visibility or access
  to the content are not listed, though the actions would allow them.
- Bulk Retire (both listings) goes to a confirmation at `/aim/review/retire`
  (`AimFactRetireMultipleForm`). `RetireFactAction::executeMultiple()` only
  stores the selection in the user's private tempstore, as core's delete
  action does; `execute()` retires its one fact at once. Code that runs the
  action on facts must use `execute()` and check the `retire` operation
  first.
- `/admin/content/aim-facts/{aim_fact}/edit` (`AimFactForm`,
  `administer aim`) - no "Create new revision" checkbox: a text change is
  always a new revision (see "Fact revisions"). The text field says when
  to correct the wording and when to add a new fact instead; the log
  message field is saved only with a text change. Laid out like the node
  form: subject, text, source and category (a select from
  `aim_category`) on the left; status (scope, author, created, last saved,
  grounding score, trusted, asserted, expires) and the revision log in Gin's sidebar
  (`AimHooks::ginContentFormRoutes()`; vertical tabs without Gin). The Revisions tab
  (`/admin/content/aim-facts/{aim_fact}/revisions`, core's
  `VersionHistoryController`) lists the edits, with view, revert and
  delete per old revision, all on `administer aim`.
- `/admin/content/aim-facts/add` - bundle picker, then `AimFactForm`
  per scope (`/admin/content/aim-facts/add/{aim_scope}`).
  Gated by the per-scope `create {scope} aim facts` permission (or
  `administer aim`).
- `/admin/config/system/queue-ui` - manual consolidation-queue trigger.
- `/admin/config/aim/settings` (`AimSettingsForm`, `#config_target`-backed)
  - consolidation thresholds, the chatbot recall cutoff,
  the `log_audit`/`log_verbose` checkboxes (see "Logging"),
  and the extraction/consolidation prompt text, all
  admin-editable, no code deploy needed. The requested output *shape*
  (the JSON schema extraction/consolidation parse against) is not
  editable here - it's parsed by PHP downstream and isn't safe to hand to
  a text field.
- `/admin/config/aim/scopes` - the scopes: drag to order, edit each
  one's wording, Enabled and type settings (the user scope's
  role-visibility grid), add or delete.

---

## Recipes

`recipes/<name>/` holds Drupal Recipes for sites that want a starting
point. Apply one from the site root (recipes are applied by path):

```bash
ddev drush recipe /var/www/html/web/modules/custom/aim/recipes/<name>  # container path on this dev site; use modules/contrib/aim/... elsewhere
```

- **`aim_demo_library`**: a fictional community library (site identity,
  chat persona, recall cutoff) plus its 30 facts and
  eight literals as default content in `content/`. This site's demo kit
  (its pre-flight and reset steps are in the recipe README) is reset with it. The first archetype
  starter kit ([ADR-0014](adr/resolved/0014-usecase-archetype-starter-kits.md)).
  Details and caveats in its [README](recipes/aim_demo_library/README.md).
- **`aim_personal`**: one person's memory over MCP and OAuth, on a site of
  its own: `user` and `case` scopes only, a purpose statement in
  `server_instructions`, no widget, closed registration
  ([ADR-0066](adr/0066-one-instance-one-recipe.md),
  [README](recipes/aim_personal/README.md)).
- **`aim_console`**: a layer over either of the above, putting Site Agent's
  chat in as the staff console (`aim_site_agent`, the Memory toolset only,
  Site Agent's own toolsets disabled, model left on the default). Not
  strict, so it applies over an existing Site Agent
  ([README](recipes/aim_console/README.md)).
- **A recipe can't import all of `site_agent`'s config**: `'*'` includes
  its optional chat search index, which needs `search_api_db`, and the
  import fails. `aim_console` lists the toolsets by name.
- **A recipe installing `aim_tool_oauth` must set the tools' OAuth scopes.**
  Modules install in config-syncing mode, so `aim_tool_oauth_install()` runs
  before the tool configs are imported, finds none and stays silent.
  `aim_personal` sets them with `setThirdPartySettings` actions, and
  `AimPersonalRecipeTest` fails without them.
- **Scripted tests carry chat history.** The demo assistant uses
  `allow_history: private_tempstore_pool`, so running it twice in one PHP
  process (one `drush php:eval`, say) carries the first question's history
  into the second. Browser sessions are unaffected; use one process per
  question. Reported 2026-10-19 on a test site, not verified here.
- **Facts as recipe content skip `remember()`.** Core's importer saves
  entities directly, but calls `validate()` first, so the Guardrails
  constraint on `text` still runs (a violation aborts the apply). With
  `index_directly` on (the default) they are embedded and indexed as they
  are imported (verified 2026-10-10, 31 facts); with it off, run
  `drush search-api:index aim_vector_index` after applying.
  `aim:remember --file` goes through `remember()` and always indexes.
- **No `aim_mcp` recipe, deliberately.** The remote-MCP stack is already
  shipped: `aim_tool` carries the tool configs, `aim_tool_oauth` the
  scopes and the tool-gating settings, and the `simple_oauth`/`mcp_server`
  defaults match what this site runs, apart from the key paths (aim's MCP
  server instructions come from `aim_tool_oauth`'s alter hook, not
  config). What is left is manual (key generation,
  HTTPS exposure, the `provide` composer workaround), which a recipe
  cannot do. See `aim_tool_oauth`'s [DEVELOPING.md](modules/aim_tool_oauth/DEVELOPING.md).
- **Validate without applying** (read-only, catches schema errors and
  config actions aimed at extensions that aren't installed):

  ```bash
  ddev drush php:eval '\Drupal\Core\Recipe\Recipe::createFromDirectory("/var/www/html/web/modules/custom/aim/recipes/<name>");'
  ```

  (`modules/custom/aim` is this dev site's path; use `modules/contrib/aim`
  where the module is installed by Composer.)

  No output means valid. `aim_demo_library` has been applied to this
  site (2026-10-10) and to a fresh install (2026-10-19).
- Config actions on config entities use `setProperties` (dotted keys reach
  nested values without replacing the rest); `simpleConfigUpdate` is for
  simple config like `system.site` and `aim.settings`.

---

## Default content export

```bash
ddev drush content:export aim_fact --dir=/var/www/html/web/modules/custom/aim/recipes/<name>/content  # dev-site path
```

Drush's command wraps core's exporter; core's own `dr` script and
`web/core/scripts/drupal` fail under this project's layout. Without an ID
it exports every fact (`--bundle=site` narrows it). `created`/`changed`
are left out by core, so imported facts are dated by the import. Pure read of entity
field data - never touches search_api/the vector collection table;
reindex after import is required regardless. Don't use
`--with-dependencies` to carry `uid` through - the exporter includes the
**pre-hashed password** on any exported user account. Anonymous
authorship on re-import is accepted, not a problem to solve.

## Model-call logging

Model calls tagged `aim_*` (`aim_extract`, `aim_consolidate`,
`aim_consolidate_verify`, `aim_consolidate_merge`, `aim_ground`), plus the
chat assistant's `ai_agents_aim_chatbot` (applied by `ai_agents`), are
recorded by `ai_logging` as `ai_log` entities, prompt and response text
included ([ADR-0060](adr/resolved/0060-adopt-ai-logging-for-model-calls.md)). Browse
them at the Views listing `ai_logs`.

`ai_logging.settings` is **site-wide, shared with every module**, and aim
no longer writes to it (the update hooks that did were removed). A site
turns it on at `/admin/config/ai/logging/settings`: `prompt_logging` and
`prompt_logging_output` on, `prompt_logging_tags` empty (every model call
is logged; this site) or listing
`ActivityBackendInterface::LOGGED_TAGS` (an exact match, no wildcard, so
**with a list, a new aim tag must be added to both that constant and the site's list**;
`AimCallTagsTest` guards the constant against the code). Retention has no
per-tag control. This site runs 10000 entries or 90 days. Untagged calls
(the vector index's embeddings) are not logged. A fresh install records
nothing until set up as above; `aim:status` passes that (logging is the
site's choice) but fails a half setup: on with an aim tag missing or
excluded, replies off, or under 90 days kept. The demo recipe's pre-flight
also fails while logging is off. Planned, not built: an opt-in aim setting
(TODO.md).

`AimCallLogSubscriber` adds `aim_run_id` and `aim_duration_ms` to each call's
debug data, which lands in `extra_data`; group a replay with `setRunId()`.
Query with `JSON_VALUE`:

```sql
SELECT model, COUNT(*), AVG(JSON_VALUE(extra_data, '$.aim_duration_ms')),
       SUM(tokens_input), SUM(tokens_output)
FROM ai_log WHERE JSON_VALUE(extra_data, '$.aim_run_id') = :run GROUP BY model;
```

**Implementers:** these rows hold the text of what visitors and documents
said. Stealth mode (a presave hook on `ai_log` that blanks `prompt`,
`output_text`, `response_text`, `configuration` and `extra_data`; blanking
the prompt alone is not enough, a response can repeat it) is not built and
is off. Decide before real data goes in; a personal-memory site will want
it, a business site may not.
