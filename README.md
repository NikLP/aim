# AIM - Drupal AI memory infrastructure

This module is under heavy development. Feedback at any level is
appreciated. Some claims in this file may be out of date. The config that
ships here is almost certain not to work on your setup unmodified - see
[DEVELOPING.md](DEVELOPING.md)'s setup runbooks for what to change and
why.

**Status: PoC working end to end.** A real `aim_fact` entity, indexed
through Search API's AI Search backend into a MariaDB `VECTOR` column,
with real embeddings generated locally via Ollama and real semantic
queries returning correct results. `drush aim:extract` turns raw text
into classified, scoped facts via a chat provider call; `drush
aim:remember`/`aim:recall` let an agent that has already done its own
reasoning write and query facts with no extra chat call. See
[CLAUDE.md](CLAUDE.md) for current build state and
[adr/](adr/0000-index.md) for the decisions made building it, including
[ADR-0010](adr/resolved/0010-drupal-native-agent-memory-rationale.md), the
original deeper rationale (market comparison, risk analysis) this repo's
other ADRs are downstream of.

## The premise

Businesses are going to want in-house agentic memory as model costs fall,
the same way they wanted in-house CMSs once web publishing got cheap.
This project asks whether that's buildable in Drupal now, cheaply enough
to be worth having ready, rather than waiting for the market and buying
in later.

It is assumed you won't use this module for classified information - an
AI agent that isn't sovereign (local) can expose your data. This is a
PoC with the view that it will be used with a local reasoning model in
future.

## Why Drupal, why SQL

Agent-memory frameworks (Mem0, Zep) build custom infrastructure - graph
stores, hierarchical extraction pipelines, hot/warm/cold tiering, ABAC -
for things Drupal already ships:

| Concept (Mem0/Zep) | Drupal equivalent |
| --- | --- |
| Graph of context objects + relationships | Entity Reference fields |
| Vector embedding per object | `VECTOR` field via `ai_vdb_provider_mariadb`, on the same entity |
| `user_id`/`agent_id`/`run_id`/`org_id` scoping | User entity, Role, a case/session entity, a site-global bundle |
| Provenance (fact -> source episode) | Entity reference to the source content/interaction |
| Audit trail | Non-destructive supersede edges (`retired`/`superseded_by`), revisions for manual text edits (who, when, why) + an IDs-only audit log |
| Governed at the data layer | Permissions/roles, plus a `trusted` flag reviewers set (draft-to-trusted) |
| Policy versioning | Config export/sync |

MariaDB 11.7+'s native `VECTOR` type and HNSW `VECTOR INDEX`, wrapped by
`drupal/ai_vdb_provider_mariadb` as a provider for `drupal/ai` and Search
API, closed the last technical gap: vectors now live in the same
transactional database as everything else Drupal stores, instead of a
bolted-on vector service.

## Scope model

Five memory categories, composable at retrieval the way Mem0 composes
`user_id`/`agent_id`/`run_id`:

- **User/developer memory** - per-account, permission-gated.
- **Role memory** - shared across everyone holding a role ("what Editors
  collectively know"). No off-the-shelf competitor (Mem0, Zep) does this
  natively - the candidate differentiator.
- **Site memory** - one global/org-scoped graph of facts about the site
  itself.
- **Case memory** - facts about one piece of ongoing work with a start
  and an end (a support case, a site redesign), grouped under a case ID
  the scope mints or takes from a case name. A case entity with workflow
  states (open -> assigned -> resolved) is not built.
- **Entity memory** - a fact about one specific piece of site content
  (a node, a media item, anything with its own Drupal access model),
  visible to whoever can already see that content rather than through a
  flat permission. Added later than the original four
  ([ADR-0027](adr/resolved/0027-entity-scope.md)), as the bridge point for a future
  integration with Annotations (human-curated site knowledge).

## How it works

- **Storage:** entities with `VECTOR` fields via `ai_vdb_provider_mariadb`,
  in-database, full transaction support.
- **Processing:** Queue API plus a dedicated crontab entry, separate from
  `hook_cron` - consolidation runs unattended, not on the live request
  path. Extraction runs when called (Drush or the ingest form), and there
  is no decay: a fact leaves recall when it is retired or its `expires`
  date passes.
- **Governance:** every candidate fact passes through `drupal/ai`'s
  Guardrails before it's written (today a length limit and a no-markup
  rule; a personal-data check is designed but parked in
  [ADR-0056](adr/0056-personal-data-write-gate.md)). A fact written with
  the text it came from is checked against that text by a decision model
  (the grounded check, [ADR-0037](adr/resolved/0037-transient-source-passages-for-grounding.md));
  the text is not kept in the fact (its model call is logged, ADR-0060), and the check can send a fact to
  review or only record its score; it never trusts one. A
  lightweight `trusted` flag is the draft-to-trusted human-review gate,
  and permissions decide it: a writer who may trust facts in a scope
  writes trusted facts there, anyone else's wait for review
  ([ADR-0065](adr/resolved/0065-permissions-are-trust.md)) - `recall()`
  excludes untrusted facts by default. Content
  Moderation was considered and not adopted (same addendum). One deliberate
  exception either way: an entity flagged as synchronizing
  (`setSyncing(TRUE)`, which core's Migrate destinations set on
  everything they save) skips both Guardrails and the consolidation
  queue - a migrated corpus is stored exactly as given.
- **Exact values:** `literals` holds values that must be exact (a phone
  number, a URL). A fact can point at one with `[literal:key]`, and the
  assistant has a lookup tool for them. The value is read live as the person
  asking, so it is never stale or copied, and a fact naming a value they may
  not see is withheld. See [DEVELOPING.md](DEVELOPING.md)'s "Exact values
  from `literals`".
- **Non-destructive consolidation:** merging or discarding a fact never
  deletes it. It is retired (kept for audit, excluded from recall) with a
  recorded reason, and a merge creates a new fact rather than overwriting
  one, so any decision can be reversed. A proposed merge must also pass a
  faithfulness check by a second model, else both facts are kept.
- **Sovereignty:** extraction/consolidation reasoning can run against a
  local model (Ollama, via `drupal/ai`'s provider support) for
  deployments where data can't leave the customer's infrastructure.
  Embedding generation is cheap enough to self-host regardless.

## Who can do what

Grant these per role at `/admin/people/permissions`. `{scope}` is site,
role, user, case or entity.

| To let a role | Grant |
| --- | --- |
| Ask for facts in chat (which only answers, by default) or over MCP | `recall aim facts`, and `view {scope} aim facts` for each scope |
| Save facts that wait for review | `remember aim facts`, and `create {scope} aim facts` |
| Save facts that skip review | The same, plus `trust {scope} aim facts` |
| Review other people's facts | `review aim facts`, plus both `view` and `trust` for each scope they review |
| Use the memory tools in Site Agent | `use memory toolset`, plus the rows above |
| Connect Claude or another MCP client | `access mcp server` and `grant simple_oauth codes`, plus the rows above |
| Edit, un-retire or delete facts | `administer aim` |

Reviewers work at `/aim/review`, linked in the user account menu. It shows
only the scopes they may both view and trust. They trust a fact to accept it
or retire it to reject it. Retiring asks first, because only someone with
`administer aim` can bring a fact back. In Site Agent's chat, `/review` shows
the oldest waiting facts with the same two choices.

`view user aim facts` shows facts about every user. To let a role see facts
about some people only, leave it off and use the role visibility settings on
the user scope's form. Those facts are not listed at `/aim/review`.

## Which models it needs

Any `drupal/ai` chat provider runs aim: extraction, consolidation and the
merge check all work on it, and a fresh install uses the site's default
chat model with no setup. A decision model (a provider with the Decision
operation, which answers typed questions with a probability instead of
writing text) is optional.

| Job | Chat model only | With a decision model |
| --- | --- | --- |
| Extract facts from text, write a merged fact | Yes | Still a chat model: a decision model can't write |
| Decide whether two facts are the same, check a merge | Yes | Can run on it instead: faster, with a threshold you can tune |
| Grounded check (is a fact stated in the text it came from) | Not yet | Yes |
| Time check (is a fact only true until a date) | Not yet | Yes |
| `literals_finder` (exact value from a question) | No | Yes |

On a site with chat models only, both checks are off, so the writer's
permissions decide alone whether a fact starts trusted
([ADR-0065](adr/resolved/0065-permissions-are-trust.md)): give writers
`create` without `trust` in a scope and their facts wait for review. For
staff, Site Agent (`aim_site_agent`) adds a person's check before the save:
each `aim_remember` call shows a card listing every fact for approval.
Leave `literals_finder` off too: without a decision model it finds
nothing, while exact values still work through `[literal:key]` tokens in
facts and lookup by key.

Measured on this project's test sets (2026-11-18), a frontier chat model
judged merges and pairs as well as a decision model, at about 4 to 5
times the time per call; a small local chat model is untested. Detail in
[adr/model-call-budget.md](adr/model-call-budget.md), "Accuracy".

## How accurate is the search, and what can you tune?

Finding the facts closest in meaning to a question would mean comparing
the question against every stored fact. That gets slow as memory grows, so
MariaDB builds an index: a map that lets it jump straight to the right
neighborhood instead of checking everything. The catch is that the map is
approximate. Most of the time it returns exactly what an exhaustive search
would. Occasionally it misses one of the closest few.

We measured this rather than assuming it. On a test memory of about 5,000
facts, MariaDB's out-of-the-box settings missed roughly 3 to 12 of every
100 of the truly closest facts. Two dials fix that, and both ship set:

- **How well the map is connected (called `M`).** More routes between
  neighborhoods means fewer dead ends, at the cost of a slightly bigger
  index. We use 16. MariaDB's own default is 6, which is too low. This is
  fixed when the index is created, so changing it later means rebuilding
  the index once (seconds, for thousands of facts).
- **How many places it checks per question (called `ef_search`).** More
  means it looks at more candidates before answering, at the cost of a
  slightly slower search. We use 100. MariaDB's default is 20. You can
  change it any time in the search server's settings.

With those two, every test question matched the exact answer, in 1 to 6
milliseconds per search. Raising `M` further did not help and made
searches slower.

Two more things help. Facts about one person are looked up through a
sorted list of who owns what, so searching one user's memory is exact
rather than approximate, unless that user holds a large share of
everything. And a small memory does not strictly need the map: an
exhaustive search takes about 18 ms at 5,000 facts and 180 ms at 50,000,
then gets slow.

What this does not promise: an approximate index cannot guarantee 100%,
the test used made-up facts, and it was one size. Re-check when your
memory grows about tenfold, when you change the embeddings model, or when
you upgrade the vector provider. How, and where these settings live, is in
[DEVELOPING.md](DEVELOPING.md); the measurements are in
[ADR-0023](adr/resolved/0023-hnsw-tuning-and-thin-provider-shim.md).

## A second surface: generative/planning use

The same extraction/consolidation pipeline, run *before* a site exists,
could turn a discovery conversation into a **Drupal Recipe** (spec ->
buildable site) - content types, fields, taxonomy, seed content,
scaffolded directly from the conversation. Higher-stakes than
retrospective memory: an AI-generated Recipe mutates live site structure,
so it requires a dry-run/human-review gate before `drush recipe apply`,
same principle as the human-review gate on memory facts. Design only, not
yet built - see [ADR-0035](adr/0035-standing-constraints-action-gate.md).

## Requirements

- Drupal 11.4+
- MariaDB 11.8 LTS (via `drupal/ai_vdb_provider_mariadb`; plain MySQL's
  `VECTOR` type has no self-hostable indexed ANN search)
- `drupal/ai` (provider abstraction, Guardrails submodule)
- Local Ollama for zero-API-key development

`aim` ships five scopes (`site`, `role`, `user`, `case`, `entity`) as
config, each switchable off on its edit form (ADR-0063). Submodules,
each with its own requirements and setup:
[aim_chatbot](modules/aim_chatbot/README.md),
[aim_tool](modules/aim_tool/README.md),
[aim_tool_oauth](modules/aim_tool_oauth/README.md),
[aim_site_agent](modules/aim_site_agent/README.md) (Site Agent's chat),
[aim_benchmark](modules/aim_benchmark/README.md) (dev tool, optional).

## Getting started

1. Set up an AI provider and choose default Embeddings and Chat models at
   `/admin/config/ai/settings`: aim's vector search names no model of its
   own and takes these when it is installed. To set them later, or change
   them, see [DEVELOPING.md](DEVELOPING.md)'s "Setting up vector search"
   runbook.
2. Enable `aim`, and `aim_chatbot`/`aim_tool` as needed. Disable any
   scope you don't want at `/admin/config/aim/scopes`.
3. Try it: `drush aim:remember "some fact" --scope=site --uid=1` (Drush
   writes need the account they run as), then
   `drush aim:recall "some fact"`. For an unattended pipeline,
   `drush aim:extract <file> --uid=1` classifies and stores facts from raw text; the
   Content > AIM facts > Ingest form (`ingest aim facts`) does the same, plus
   one-fact-per-line and JSON imports without a model. A fact with an end
   date (`--expires=2026-10-16`) retires itself once it passes; add
   `drush aim:expire` to the crontab (Drupal cron also runs it).
4. For a remote MCP client (Claude.ai/Claude Desktop, no Drupal session),
   enable `aim_tool_oauth` - see its own
   [README.md](modules/aim_tool_oauth/README.md)/
   [DEVELOPING.md](modules/aim_tool_oauth/DEVELOPING.md) for the setup
   runbook.

5. Optional logging, at `/admin/config/aim/settings`: warnings and errors
   (rejected writes, blocked merges, a suspended queue) always go to the
   `aim` log channel. `log_audit` adds writes, consolidation decisions and
   trust/retire actions; `log_verbose` adds recall, embedding cache and
   extraction detail. Both default off. Recall query text is logged only if you
   also tick `log_query_text` (personal data, for short investigations).
   Separately, the prompts and replies of aim's model calls are recorded by
   `ai_logging` (admin listing `ai_logs`; the module's own site-wide
   retention applies, and it records nothing until a site enables it), so extraction and consolidation decisions can be reviewed. They
   can contain what visitors and documents said; a stealth option to store
   nothing is planned, not built (ADR-0060).

To see it working with a story already loaded, apply the
[community library demo recipe](recipes/aim_demo_library/README.md) to a
fresh site (verified on a fresh Drupal 11.4 install 2026-10-19, see its
README). For one person's own memory
in Claude, on a site of its own, there is
[`aim_personal`](recipes/aim_personal/README.md).

Full command reference and the developer API are in
[DEVELOPING.md](DEVELOPING.md). What is tested, and what is not yet, is in
[TESTS.md](TESTS.md) (PHPUnit kernel, unit and functional tests, run
command in DEVELOPING.md's "Running the tests").
