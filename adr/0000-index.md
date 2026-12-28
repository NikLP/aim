# ADR index

Architecture Decision Records for the `aim` module.

## Clusters (reading map, 2026-10-08)

The Active table is one list; these are the threads running through it.

- **Literals and the finder** - [0040](../../../contrib/literals/DESIGN.md)
  (in the `literals` repo: what literals is for; absorbs the former 0048
  and 0052), [0061](0061-how-aim-uses-literals.md) (how aim uses it, answer
  modes),
  [0046](0046-core-cutoff-time-axis-and-shared-gist-finder.md); parked
  extensions and the gist vocabulary in [0049](0049-finder-family-parked.md).
- **Annotations bridge** (prerequisites cleared 2026-10-11, bridge module
  unbuilt; the WebMCP direction may supersede part of it) -
  [0024](0024-annotations-integration-target-scoped-promotion.md) (with the
  former 0041 and 0042), [0043](0043-content-truth-drift-audit.md).
- **Write-path gate and decision models** -
  [0002](resolved/0002-governance-deferred-guardrails-mandatory.md),
  [0064](resolved/0064-revisions-for-fact-edits.md) (revisions for fact edits, built 2026-11-01),
  [0065](resolved/0065-permissions-are-trust.md) (permissions are trust: write-path cuts, built 2026-11-01),
  [0037](resolved/0037-transient-source-passages-for-grounding.md) (the grounded check, built 2026-10-11, with the gate semantics of the former 0033),
  [0056](0056-personal-data-write-gate.md) (personal-data gate, parked),
  [0021](0021-jev-typed-decision-provider.md) (decision models: a hosted SystemOne-compatible endpoint live, local parked, with the former 0038),
  [0035](0035-standing-constraints-action-gate.md),
  [0036](resolved/0036-memory-algorithm-appraisal.md) (research).
- **Chat, tools and front ends** - [0008](resolved/0008-chatbot-integration-mechanism.md)
  (superseded by 0062), [0044](resolved/0044-tool-api-method-attributes.md),
  [0016](0016-document-ingestion-ui.md), [0029](0029-context-carrying-turns.md),
  [0062](resolved/0062-chat-on-the-shared-tools.md) (chat on `aim_tool`'s tools),
  [0067](0067-person-approved-calls-skip-grounding.md) (a fact approved on a Site Agent card skips the grounded check).
- **Scopes** - [0063](resolved/0063-scopes-as-config-on-core-plugins.md) (scopes as config on core plugins),
  [0068](0068-case-entity-module.md) (cases as entities in `aim_case`, proposed),
  [0069](0069-microsite-scope-group-from-domain.md) (a microsite scope from the domain's group, proposed).

## Active

Still carrying work, proposed, or deferred.

| ADR | Title | Status |
| --- | --- | --- |
| [0016](0016-document-ingestion-ui.md) | Document ingestion via a Drupal form: three modes, one shared core | Mode 1 built 2026-10-02; Mode 2 not built, and must write untrusted whoever runs it (ADR-0065); Mode 3 out of scope |
| [0021](0021-jev-typed-decision-provider.md) | Decision models: a hosted SystemOne-compatible endpoint is the live path, local models measured and parked; absorbs the former 0033 (processing modes) and 0038 (local models, small-machine runbook) | Accepted as current state, rewritten 2026-10-11; pass bar, retention and per-model config open (TODO.md) |
| [0024](0024-annotations-integration-target-scoped-promotion.md) | Annotations bridge: facts scoped to annotation targets, review as promotion; absorbs the former 0041 (Webform pre-fill) and 0042 (fact-compiled briefs) | Proposed - design only; prerequisites cleared (the `trusted` flag built, Annotations has a write path, `scope: entity` built); bridge module unbuilt; 2026-11-23 addendum: aim writes annotations, interim facts on a case (ADR-0068) |
| [0029](0029-context-carrying-turns.md) | Context-carrying turns: mention tokens, an API-first console with context chips, `batch_id` provenance, one review pipeline | Parked 2026-10-30 (accepted 2026-09-30) - nothing built; trimmed to mention tokens, the console and `batch_id` |
| [0031](0031-cron-fallback-for-queue-processing.md) | Opt-in `hook_cron` fallback for queue processing, alongside the dedicated crontab | Proposed 2026-09-30 - design only, not built (ADR-0057's `hook_cron` expiry sweep is a separate, built thing); amends 0003 |
| [0032](0032-dated-category-listing-for-quick-notes.md) | No `event` scope for diary-style notes: category + `asserted` date, a non-vector list method, and tid-based capture in the Tool API | Proposed 2026-10-01 - design only, not built; category parts follow 0059 (single-valued) |
| [0035](0035-standing-constraints-action-gate.md) | Standing constraints: structured "don't build X until Y" facts enforced by a deterministic action-layer gate, semantic recall advisory only | Proposed 2026-10-01 - design only, not built |
| [0040](../../../contrib/literals/DESIGN.md) | Literals (in the `literals` repo, drupal.org): a standalone `literal` entity (name, key, value, gist, type, restricted flag) found by a decision-model chooser over the whole menu; values never reach the model; a find-and-gate layer for things, not a chat-cost trick; consumers use tokens, `literals.lookup` and the finder as a gate; absorbs the former 0048 (token literals resolve for the asking account) and 0052 (what literals is for) | Accepted, current state, merged 2026-10-22 (history in git); aim's side split into 0061 on 2026-10-23; supersedes 0039 |
| [0043](0043-content-truth-drift-audit.md) | Content-versus-truth drift audit: live facts as an independent reference, a typed decision flags published content that contradicts them, human resolves | Proposed 2026-10-04 - design only, not built; needs a content index and a measured false-positive rate |
| [0046](0046-core-cutoff-time-axis-and-shared-gist-finder.md) | Where core stops: time as a retrieval axis instead of a `kind`, sibling modules for other semantics, literals standalone; absorbs the former 0045 (memory kinds: `aim_fact` is semantic by design, defer a `kind` field) | Proposed 2026-10-04, updated 2026-10-08 - pieces 1-3 design only; 4 done, 5 became `literals_finder` + 0049 |
| [0049](0049-finder-family-parked.md) | The finder family (merged 2026-10-08 from 0049/0050/0051): an inline `@` picker over pluggable providers, a decision-model meaning navigator choosing by gist, and a tool picker; model only picks from an enumerated, access-filtered list ; absorbs the former 0053 (the gist vocabulary) | Parked 2026-10-08 - design only, nothing built; WebMCP may supersede the widget half |
| [0057](0057-dates-resolved-and-confirmed-before-write.md) | Dates resolved and confirmed before write: the chat assistant states the calendar date in its confirmation, fact text carries the date, an end date sets `expires` (plus the expiry sweep), extraction resolves against the document date, time-limited facts never UPDATE-merged into permanent ones | Proposed 2026-10-11 - points 3, 5, 6, the expiry sweep and half of 7 built; the 2026-11-12 write-time time check built (default off), stance narrowed to no time reasoning at recall; chat date confirmation, extraction dates and persona wording not |
| [0056](0056-personal-data-write-gate.md) | No personal data stored unless authorized: refuse names and contact details at write time (patterns plus a decision-model check), authorized by `user` scope or a permission, never by a model; grounded check inline, no stored passages | Parked 2026-10-11 (proposed 2026-10-10) - design only; revisit later. Its "no stored passages" was overtaken by 0060 |
| [0058](0058-htmx-4-for-admin-forms.md) | htmx 4 for self-saving admin controls: per-row trusted toggle and the role-visibility matrix as candidates, plus the chat's fact Edit button on core's htmx 2 | Proposed 2026-10-13 - feasibility study only, nothing built |
| [0061](0061-how-aim-uses-literals.md) | How aim uses literals: tokens replaced at recall as the viewer, `aim_literal` over `literals.lookup`, the finder as a gate ahead of the chat model (measured), no scope or mirror; the finder as a source in `aim_recall` (addendum); convert-a-fact and answer modes designed | Built 2026-10-08 to 10-15 (sections 1-2); finder in recall built 2026-11-16 (addendum, reverses "recall does not call the finder"); tokens on write proposed 2026-11-26 (second addendum); `aim_literal`, `recall_literals` and the chat gate kept 2026-12-04 (third addendum); rest of section 3 unbuilt, tracked in TODO.md; split out of 0040 2026-10-23 |
| [0059](0059-single-valued-category-and-ingress-labelling.md) | Single-valued, indexed `category` that recall can filter on, set on every write route (labelled on ingress); free tagging becomes a scope-module concern | Accepted 2026-10-30 for single-valued `category`, built 2026-11-18; the rest proposed (now including the generic `recall()` filter seam from 0030), not built |
| [0066](0066-one-instance-one-recipe.md) | One instance, one recipe, one plugin: each use of AIM on its own site, its purpose in `server_instructions`, a plugin only for what a connector can't carry | Proposed 2026-11-07; `aim_personal` drafted and tested on a test site, no plugin built |
| [0067](0067-person-approved-calls-skip-grounding.md) | A fact approved on a Site Agent card is the person's own words: Site Agent marks person-approved calls on the Tool API invoker (`SiteAgentInvokerCapability::PersonApproved`), aim skips the grounded check for them; trust stays the writer's permission | Built 2026-11-15 as a stopgap: Site Agent patch applied locally, aim side built; upstream issue filed as site_agent#3638825 (2026-11-17) |
| [0068](0068-case-entity-module.md) | Cases as entities in an optional `aim_case` module: same `case` plugin ID with a swapped class, an `aim_case` entity (open/closed, end day), closing retires the case's facts and reopening restores them, the end date closes a case through a `hook_aim_expire()` seam in core's sweep | Proposed 2026-11-16, nothing built |
| [0069](0069-microsite-scope-group-from-domain.md) | A microsite scope in an optional `aim_group_domain` module: subject is a group, recall on a domain returns its group's facts (`group_context_domain`, as LocalGov Microsites uses); literals asked for a group field with access and a per-group resolver, no change to its key model | Proposed 2026-11-22, nothing built; write/trust per group and site facts on microsites open |

## Resolved

Built and verified (or a standing decision with nothing left to build),
with any leftover items moved to [TODO.md](../TODO.md). A resolved ADR
remains binding, it just has nothing left to build.

| ADR | Title | Status |
| --- | --- | --- |
| [0001](resolved/0001-storage-and-scope-model.md) | Storage and scope model | Accepted; scope-model deviation resolved 2026-09-15 |
| [0002](resolved/0002-governance-deferred-guardrails-mandatory.md) | Governance deferred for PoC; Guardrails mandatory from day one | Resolved 2026-10-30: Guardrails on every write and the `trusted` gate built (flag 2026-09-28, override gated 2026-10-19, writer-based starting trust 2026-10-22); `trusted_by` in TODO.md, revisions built as 0064 |
| [0003](resolved/0003-async-processing-dedicated-crontab.md) | Async processing via Queue API and a dedicated crontab, never `hook_cron` | Accepted; enqueue mechanism updated 2026-09-26; `hook_cron` kept as a stopgap for the expiry sweep only (0057) |
| [0004](resolved/0004-sovereignty-and-poc-build-order.md) | Sovereignty option and zero-API-key PoC build order | Accepted - standing principle; a local chat model optional since the 2026-11-08 addendum |
| [0005](resolved/0005-consolidation-algorithm.md) | Consolidation algorithm: ADD/UPDATE/DELETE/NOOP with soft supersede | Accepted - built |
| [0006](resolved/0006-agent-native-write-path.md) | Agent-native write path bypassing extraction's LLM call | Accepted - built |
| [0007](resolved/0007-user-scope-requires-real-account.md) | User-scope facts must reference a real Drupal account | Accepted - built; extraction mechanism superseded by 0011 |
| [0008](resolved/0008-chatbot-integration-mechanism.md) | Chatbot integration: `ai_agents` tools, not a CCC content source; addendum 2026-10-08 holds the former 0034 (split public read-only and staff write assistants, gated by tool permission) | Superseded 2026-10-30 by 0062; the CCC decision (tools, no content source) still stands; split-assistants addendum moot, split parked in BACKLOG.md |
| [0009](resolved/0009-recipe-apply-safety-gate.md) | No unattended `drush recipe apply` on an AI-generated recipe | Retired 2026-10-02 - subsumed by 0035's action gate; never built |
| [0010](resolved/0010-drupal-native-agent-memory-rationale.md) | Original rationale, market appraisal, and risk analysis (folded in from repo root 2026-09-10) | Founding rationale; binding decisions superseded by 0001-0009; open questions live in BACKLOG.md |
| [0011](resolved/0011-extraction-explicit-subject-uid.md) | Extraction never guesses scope=user account matches; requires explicit `--subject-uid` | Accepted - built |
| [0012](resolved/0012-fact-relation-graph.md) | Fact-to-fact relation graph and multi-hop retrieval | Retired 2026-10-11 (parked 2026-10-08) - no consumer; revisit trigger in BACKLOG.md |
| [0013](resolved/0013-mcp-tool-exposure.md) | MCP tool exposure via Tool API (`tool`/`mcp_server`/`mcp_server_tool_bridge`) | Accepted - built and OAuth-authenticated, 2026-09-12/13 |
| [0014](resolved/0014-usecase-archetype-starter-kits.md) | Use-case archetype starter kits via Recipes | Retired 2026-10-11 (parked 2026-10-08) - two Recipes exist; revisit trigger in BACKLOG.md |
| [0015](resolved/0015-immediate-consolidation-considered-deferred.md) | Immediate post-write consolidation via kernel.terminate | Deferred - closed by `index_directly`, shipped on since 2026-11-26 |
| [0017](resolved/0017-query-embedding-cache.md) | Query-embedding cache via a drupal/ai event subscriber | Accepted - built and verified 2026-09-27 |
| [0018](resolved/0018-index-subject-uid-with-btree.md) | Index `subject_uid` as a Search API attribute, with a BTREE index on its column | Accepted - built and verified 2026-09-26 |
| [0019](resolved/0019-recall-abstention-distance-cutoff.md) | Recall abstention via a distance cutoff, and what bounds recall quality | Accepted - built 2026-09-19/27; `aim:calibrate` follow-up in TODO.md |
| [0020](resolved/0020-verbatim-facts-consolidation-opt-out.md) | Verbatim facts: an explicit opt-out from consolidation | Retired 2026-10-30, never built: non-destructive consolidation removed its premise (no text is rewritten in place) |
| [0022](resolved/0022-exclude-retired-facts-from-vector-index.md) | Retired facts stay out of the vector index (Search API processor) | Accepted - built and rolled out 2026-09-26 |
| [0023](resolved/0023-hnsw-tuning-and-thin-provider-shim.md) | HNSW tuning (M=16, ef_search=100), and keeping the provider shim thin | Accepted - built and verified 2026-09-26; shim deleted 2026-11-23, BTREE helper 2026-11-27 (addenda) |
| [0025](resolved/0025-scope-access-plugin-type.md) | Scope-specific view access as a plugin type, not hardcoded bundle branches | Accepted - built and verified 2026-09-28; widened by 0028 |
| [0026](resolved/0026-pluggable-scope-submodules.md) | Pluggable scope submodules: ThirdPartySettings for config, ADR-0025's plugin type for behavior | Superseded 2026-10-26 by [ADR-0063](resolved/0063-scopes-as-config-on-core-plugins.md) |
| [0027](resolved/0027-entity-scope.md) | `scope: entity`: facts about an arbitrary Drupal entity, view access mirroring that entity's own | Built and verified 2026-09-29; remaining polish tracked in BACKLOG.md |
| [0028](resolved/0028-scope-type-plugin.md) | Widen the scope-access plugin into a scope-type plugin: fields, settings, and behavior in one seam | Built and verified 2026-09-29 (pieces 0-4); 2026-11-11 addendum: role plugin, per-scope fact forms |
| [0030](resolved/0030-fact-groups.md) | Fact groups: a scope-agnostic `group` field shipped as an `aim_group` submodule, plus a generic `recall()` filter seam | Retired 2026-10-30, never built: case names cover its main case; the `recall()` filter seam moved to 0059 |
| [0036](resolved/0036-memory-algorithm-appraisal.md) | Memory algorithm appraisal: what to borrow from the literature (recency/importance re-rank, RRF, decay), and what aim does badly | Resolved 2026-10-30 (research record): dated recall, top-3 consolidation, the `retired`/`expires` split and merge grounding built; re-rank and access counter parked by 0057; the rest in BACKLOG.md |
| [0037](resolved/0037-transient-source-passages-for-grounding.md) | Grounded check: a decision model checks a candidate fact against the text it was written from, at write time, nothing stored on the fact (the passage is in `ai_log`, 0060); absorbs the gate semantics of the former 0033 | Built 2026-10-11 (shadow mode on this site); trust policy per entry channel and chunking built 2026-10-19 (addendum); a reviewer's own write starts trusted 2026-10-22; enforce decision, length cap and follow-ups in TODO.md |
| [0044](resolved/0044-tool-api-method-attributes.md) | Tool API method attributes (drupal/tool MR 162): watch upstream | Resolved 2026-10-25: trigger fired, `aim_tool` adopted `#[ToolMethod]` |
| [0055](resolved/0055-decision-rationale-as-entity-scope-facts.md) | Decision rationale as entity-scope facts: validate against grep before building a `decision` entity | Retired 2026-10-12 (parked) - test never run, nothing built; revisit trigger in TODO.md |
| [0060](resolved/0060-adopt-ai-logging-for-model-calls.md) | Model-call logging through `ai_logging`, prompts and replies included; aim adds run ID and duration; stealth mode a later option | Built 2026-10-14; all data stored today, zero-data (stealth) mode planned in BACKLOG.md |
| [0062](resolved/0062-chat-on-the-shared-tools.md) | Chat on the shared tools: one `aim_recall`/`aim_remember` for chat and MCP; chat read-only by default since 2026-12-28 (addendum), saving a site's opt-in; scope gated by permissions; the tool picks its source from its Tool API invoker (trust channel until ADR-0065) and says which date recall returns; chat's evidence is the model's quote; changes ADR-0013 | Built 2026-10-25; upstream invoker parameter on tool#3583125 tracked in TODO.md, stopgap subscriber live |
| [0063](resolved/0063-scopes-as-config-on-core-plugins.md) | Scopes as config on core plugins: plugins and the five scopes move into core `aim` (literals' pattern), `status`/`description`/`weight` on `aim_scope`, the matrix becomes the user scope's settings, the scope submodules go; supersedes ADR-0026 | Built 2026-10-26, live-verified |
| [0064](resolved/0064-revisions-for-fact-edits.md) | Revisions for fact edits: `aim_fact` revisionable without Content Moderation, a revision only when `text` changes, only `text`/`grounding_score` revisioned, revise for wording vs. supersede for a changed world, erasure clears revisions; revisits ADR-0002's addendum on revisions only | Built 2026-11-01; erasure of old revisions folds into BACKLOG's `aim:erase` |
| [0065](resolved/0065-permissions-are-trust.md) | Permissions are trust: starting trust from the writer's permission alone (trust policy, `hold`, `default_trusted` and the `trusted` argument go), the grounded check demotes but never promotes (`off`/`record`/`demote`), consolidation on trusted facts only, no classifier RETIRE, no merge distance check; amends 0002, replaces 0037's trust addenda, narrows 0005 | Built 2026-11-01 |
