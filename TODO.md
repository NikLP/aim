# TODO

Living backlog, not an ADR - a decision here doesn't become binding until
it gets its own ADR entry in [adr/](adr/0000-index.md). This file is the
active list: work being done or next. Design reasoning belongs in the ADRs
(link to them, don't copy them here); finished items are deleted (git
history keeps them); things waiting on a trigger, upstream issues, parked
ideas and open design questions live in [BACKLOG.md](BACKLOG.md).

## Decide first: should the chatbot write? (raised 2026-12-06)

- [ ] **Make `aim_chatbot` read-only, with `aim_remember` as a site's
      opt-in.** Writes would come only from callers who can approve them
      (Site Agent, MCP, the ingest form, Drush); the public widget answers.
      Changes [ADR-0062](adr/resolved/0062-chat-on-the-shared-tools.md)
      (chat on both shared tools): addendum first. Decide before more
      chat-write work; several items below depend on it.
      - *Goes away:* `tool:aim_remember` on the agent, the persona's
        confirm-then-save wording, `remember aim facts` on authenticated in
        the demo recipe, the review load from members' untrusted chat
        facts, the agent's `guardrail_set`, the chat path of the
        end-of-session summary (Trust follow-ups) and of `replaces`.
      - *Stays:* session history (for follow-ups; reword its reason in the
        site's CLAUDE.md, now "confirmation before saving"), the
        finder-first gate, recall cutoffs and evals.
      - *Lost:* visitors telling the site things (the conversational
        "mouth-to-website" track) and chat saving in the showcase.
      - *Parked on branch `chatbot-today-date`:* a subscriber putting
        today's date in the prompt of agents offering aim's tools. The chat
        agent has no `aim_brief`, so without it relative dates ("closed
        until Friday") stalled or saved with no `expires` (3/6 each,
        measured 2026-12-06; 6/6 correct with it). Merge it if the chatbot
        keeps writing; delete the branch if not.
      - *Found in that run, if writes stay:* the assistant sometimes saved
        on the first turn and again after "yes, save it" (11 facts from 6
        conversations), against the persona's wait-for-confirmation rule;
        check consolidation merges such duplicates.

## Tools (raised 2026-10-25)

Filed upstream and waiting on a release (Site Agent's person-approved
marker, the `#[ToolMethod]` invoker): BACKLOG.md "Waiting on upstream".

- [ ] **Upstream: Site Agent's written-items card lists log rows and says
      "Published"** (raised 2026-11-18, not filed yet). Its
      `EntityWriteCollector` ignores only Site Agent's own records, so a
      call that runs a model on a site with `ai_logging` lists the
      `ai_log` rows as written content; an entity with no published state
      is labelled "Published". Ask for a way to extend the ignore list
      (an alter hook) and "Saved" for an entity with no published state.
      `aim_site_agent` trims its own card meanwhile
      (`preprocessSiteAgentItemsResultCard()`); keep that for the
      trusted/waiting labels once upstream changes.
- [ ] **A correction path: `replaces` on `aim_remember`** (raised
      2026-11-18, ADR first). A corrected detail ("closed until January,
      not December") leaves the old fact live: consolidation never
      compares facts with different `expires` (temporary overwriting),
      and no tool can retire one, so Site Agent asked the person to fix
      it. An optional per-entry `replaces` (a fact ID, now in recall and
      brief results) would retire that fact as superseded by the new one
      on save, if the writer may trust facts in its scope (otherwise it
      waits with the new fact for review). Open: whether an untrusted
      correction holds the old fact back or leaves it live until review.
- [ ] **`aim:consolidate --dry-run` prints every compared pair** (2026-10-22
      test report: 32 rows, 31 unrelated ADDs at 0.33-0.44, the one useful
      NOOP lost on stage). Add `--changes-only`, or make it the dry-run
      default with a flag for all rows.
- [ ] **MCP checks for `mcp_server_tool_bridge` beta5.** When
      `aim_tool_oauth` is next enabled: check the four tools list without a
      cache rebuild, that `pmu aim_tool` leaves no `mcp_tool_config.aim_*`
      behind, and that an invalid input's error names the input again
      (beta5 runs calls through `tool.runner`; this closes BACKLOG.md's
      "MCP input errors lost the input name"); refresh the "observed with
      beta3" notes in aim_tool's README/DEVELOPING.md.

## Console commands in Site Agent's chat (raised 2026-12-06)

Slash commands and fact buttons in Site Agent's main chat, for what doesn't
come up in conversation. Recall and remember stay out: chatting does both.
Commands open lists; buttons on each fact act on it, so nobody types a fact
ID. All of it lives in `aim_site_agent`; no side pane, and the public
chatbot is not involved. This is a smaller route to a console than
[ADR-0029](adr/0029-context-carrying-turns.md)'s own UI and API (parked).
Nothing below is built; order is the build order.

- [ ] **1. The command menu, `/brief` and `/clear`.**
      - Typing `/` in the message box opens a menu, usable by keyboard. A
        message that isn't a known command goes to the model as usual.
      - `/brief` adds a card to the conversation listing the newest facts
        the person may see, with scope and ID, without a model call. Read
        them from `AimRecallService::recent()`, not `aim_brief`'s output:
        the tool is written for the model and is due to change (Briefing,
        below).
      - `/clear` starts a new chat (the chat's own `reset()`); the old one
        stays in the history.
      - Commands are a fixed list in PHP, and the menu offers only those
        the person has permission for.
      - Done when: kernel tests cover the endpoint (access, and no facts
        the person can't see), and both commands work in a real browser.
- [ ] **2. Edit.** A button on each `/brief` fact and on the card shown
      after a save, for wording only (a typo, clearer phrasing): the same
      fact, with a new revision
      ([ADR-0064](adr/resolved/0064-revisions-for-fact-edits.md)). Opens
      the text in the card, saves the entity directly (no tool, no
      `replaces`), and shows the edit form's revise-or-supersede help.
      Offered on the fact's `update` access, which is `administer aim`
      today; keep that. The endpoint must call `validate()` before saving:
      the guardrails are a validation constraint, so a bare `save()` skips
      them.
- [ ] **3. Correct** (needs `replaces` on `aim_remember`, under Tools, ADR
      first). A button beside Edit, for when what is true has changed: a new
      fact supersedes the old one. It opens the fact's text in the card;
      saving is the confirmation. "The second one is wrong, it's January" in chat uses
      the same `replaces`, through the model and the approval card.
- [ ] **4. `/review`, with Trust and Retire.** Lists facts waiting for
      trust, for people who may trust them. Never offered to the model.
      Retire asks first. The facts listing's bulk actions already do both,
      so this is convenience and can wait. Retire is on `administer aim`
      today; keep that.
- [ ] **5. Offer it upstream**, once ours works: a way for a module to
      register chat commands, and direct calls shown in the transcript.
      Separate from the person-approved marker (site_agent#3638825).

How it works (read in Site Agent 1.0.4, not tried yet):

- *Pattern:* `site_agent_php`'s console (`ConsoleController`,
  `js/console.js`). Copy the approach, not the module: most of it is there
  to run PHP safely.
- *Tool writes:* `CallHandler::runAsOwner()` runs a tool as the thread's
  owner, with the tool's access checks and an audit record but no approval
  card. It marks the call person-approved, so `aim_remember` skips the
  grounded check
  ([ADR-0067](adr/0067-person-approved-calls-skip-grounding.md); needs the
  site's patch until a release has it).
- *Cards:* `element.siteAgentChat.addCard(html)` adds a card and attaches
  Drupal behaviors, so its buttons work. `attachCall()` names a direct call
  on the person's next message, so the model knows about it.

Accepted limits:

- Our cards disappear on reload, because direct calls aren't in the
  transcript. An old list is stale anyway; run the command again.
- The model sees only the first 1,000 characters of a direct call's result.
- Asking in words ("show me the brief") gets a written answer, not the
  card: Site Agent has no result card for reads.
- Site Agent says its classes and chat JS are not an API, so recheck the
  commands in a browser after each update.

To test: Site Agent is off on the demo site (2026-12-06); apply the
[`aim_console`](recipes/aim_console/README.md) recipe first.

## Briefing: background for the agent and the person (raised 2026-11-18)

Three needs, three places. The agent needs background about the service
and about the person; the person needs background about the service. Most
memory products orient the agent with a prompt telling it to load memory
at the start (aim's `aim_brief`), and the better ones load a map rather
than a sample (Claude Code's memory index, Anthropic's memory tool
listing, Memlo's `get_prime_directive`). The other way is a curated block
always in the prompt (Letta, LangMem, ChatGPT), which aim doesn't keep;
persona and purpose belong to `ai_context` (CCC). Today `aim_brief` lists
the newest 5 facts in every scope alike, which suits neither need: it
reads as everything there is, and a person's old preferences drop out
behind newer facts. Nothing below is built; order is the suggested build
order.

- [ ] **`aim_brief` in two parts, still one call.** Models don't choose a
      second tool (Site Agent never chose `aim_literal`, ADR-0061's
      addendum), so one reply carries both:
      - *Memory map* (agent <- service): a count per scope ("site: 5 of
        20"), so the model knows to recall before saying nothing is
        recorded, and the IDs of cases with live facts (there is no
        closed state: "open" means trusted, unretired, unexpired facts).
        Site, case and entity scopes become map entries, perhaps with a
        few newest site facts. Check first that a count can apply the
        same visibility as the listed facts without loading every fact
        (`AimRecallService::recent()`'s conditions), or it tells the
        model how much it can't see.
      - *About you* (agent <- person): the caller's own user-scope facts
        and their roles' facts, selected as a profile (everything
        relevant up to a cap), not by date.
      Stays pull, not pushed into the prompt: per-person data on every
      call, the reason roles stayed out of `aim_site_agent`'s live
      values section.
- [ ] **"What the site remembers about you" page** (person <- service).
      On the person's own account: their trusted facts and the ones
      waiting for review, with "this is wrong" and "please forget this"
      actions that go to review (ADR-0065: the person asking is not the
      trust grant). Transparency for user-scope data (the parked PII
      gate, ADR-0056) and self-maintaining upkeep: the people facts are
      about keep them current, rather than another review gate.
- [ ] **The chat's opening state** (person <- service). Site Agent's
      greeting above the message field, and the chat block's, could add
      "2 of your facts are waiting for review" or "3 new site facts since
      your last chat". From data aim holds; "since your last chat" needs
      a last-seen time per person, which aim doesn't keep yet.

"Catch me up" in the chat needs nothing of its own: the model reads out
the two-part brief.

## Chat quality and evals: open after the 2026-10-15/16 session

Current chat setup and figures: `modules/aim_chatbot/CLAUDE.md`. Open, in
the order I would take them:

- [ ] **Shared ai_logging settings (decided, deferred 2026-10-19).** The
      settings are site-wide and aim no longer writes them (tag list:
      `ActivityBackendInterface::LOGGED_TAGS`; see DEVELOPING.md "Model-call
      logging"; `aim:status` checks a half setup, built 2026-10-30). When a
      second site needs it: an opt-in aim setting that only appends or
      removes aim's tags and never touches retention; the settings form says
      the settings are shared; `aim:status` also flags stealth mode once
      that exists; per-tag retention goes upstream (ADR-0060). New installs:
      opt-in.
- [ ] **"Any upcoming events?" misses Code Club and Baby Rhyme Time.**
      A ranking miss, not a cutoff one (measured 2026-10-27, site's
      `demo/recall-eval/` and `demo/chat-eval/`): Baby Rhyme Time ranks 11th
      of 19 site facts, past the tool's limit, and no site fact contains
      "event", so keyword matching would not help. This site now runs a loose
      cutoff (0.60, no gap) and lets the calling model judge; abstention held.
      Candidate fix: a decision-model relevance step over a wider set (top
      20) than the chat model is handed (ADR-0036's pinned rerank), which is
      also the sovereignty case: a small local chat model is worse at
      ignoring near misses. Never fix by rewording facts or gists (feedback
      rule, Nik 2026-10-16).
- [ ] **Recall in code: keep, default or delete.**
      `AimChatbotRecallContextSubscriber` is off by default (results in
      `modules/aim_chatbot/CLAUDE.md`). Keep as an option, make it the
      default after more runs and scenarios (short category queries, unknown
      topics), or delete it (the subscriber, its test, the schema entry and
      the eval's `context` mode).
- [ ] **Upstream: a failed model call comes back as the question.**
      `ai_agents` swallows the error (`getLastError()`) and
      `ai_assistant_api` never surfaces it, so the plain processor shows the
      visitor their own question. aim works around it in the gate processor
      and both eval commands (`AgentFinishedExecutionEvent`); search the
      queue, then file.
- [ ] **`aim:chatbot-eval` can't run anonymous questions.** With the demo
      assistant closed to anonymous, every gold question without `as:`
      errors "User does not have the required role to run the assistant"
      (40 of 43 on `gold.agentblind.yml`, 2026-10-25). Running the set as
      uid 1 works but skews it (restricted values count as leaks). Run
      anonymous questions as a plain authenticated test account instead:
      a temporary copy of the set with `as: <member>` on every item without
      one works (2026-10-25: 20/23, 5 leaks, same as uid 1; the 3 misses
      are the `login` questions, parked in BACKLOG.md).
- [ ] **Review process.** Use `ai_logging`'s threads screen
      (`/admin/config/ai/logging/threads`) for reading chats; there is no
      verdict field, so labeling needs ai_eval or a small field. ai_eval
      itself (drupal.org/project/ai_eval, in composer.json, not enabled) is
      untried: trial one agent-mode target on the labeled set before
      deciding whether `AimChatbotEvalCommands` can go. The eval plan and
      its decisions are in `eval/DRAFT-eval-plan.md`; the assertion list
      there is mostly not yet kernel tests.
- [ ] **Housekeeping.** `aim_chatbot`'s shipped block still uses the plain
      processor (the demo recipe switches it to the gate), which echoes the
      visitor's question when the model is down; only the gate reports it. Recipe `literals_demo_library` does
      not grant `view restricted literals` to authenticated. The `login` literal
      resolves to nothing for signed-in visitors (the widget is signed-in
      only), so "where do I log in" correctly finds nothing; the assistant
      does not yet say "you are already signed in".

## Literals, aim's side (design in [ADR-0061](adr/0061-how-aim-uses-literals.md))

Token replacement at recall, the `aim_literal` tool, the finder-first
gate and the finder as a source in `aim_recall` (2026-11-16, ADR-0061's
addendum) are built. Work on the literals modules themselves is in
[literals/BACKLOG.md](../../contrib/literals/BACKLOG.md).

- [ ] **Unbuilt design from ADR-0061 section 3 ("How aim could use
      literals further").** Convert-a-fact (retires the fact, never one
      click; about a day, half for the form-only version; first likely use
      is ADR-0056's email fact, parked in BACKLOG.md "Personal data"); the two answer modes and "think harder" escalation (a skill,
      wired up later); copy controls
      (front-end only). Pull one out when a site needs it. Optional
      pre-gate ("is this a lookup?" ahead of the finder) only if measured
      to pay. In the demo recipe, facts that name a value could carry
      `[literal:key]` tokens (resolved by `recall()` for the viewer), so
      the widget needs no lookup call - a data-model choice, not tuning to
      pass the eval.
- [ ] **Tokens on write (proposed 2026-11-26, ADR-0061's second
      addendum).** Swap existing literals' values in fact text for
      `[literal:key]` before save, on every write path: exact or
      normalized matches automatically, near matches as suggestions at
      the existing review points; same matcher for a one-off backfill.
      Six open questions in the addendum (normalization in `literals`,
      resolving account, restricted literals, short values, suggestion
      storage, order after the grounded check). Settle those before
      building.
- [ ] **Finder-first gate: open points.** Whether gate replies go into the
      stored history; a friendlier reply than the bare template (our own
      wording: a decision model cannot write text); latency on a local decision model unmeasured; a gate-hit line in the
      review queue (design in `modules/aim_chatbot/CLAUDE.md`). The gate
      itself stays (ADR-0061's 2026-12-04 addendum).

## Plugin and skills (raised 2026-10-09, important)

- [ ] **A Claude plugin per instance
      ([ADR-0066](adr/0066-one-instance-one-recipe.md), proposed).** One
      format covers chat, Cowork and Claude Code, with a fixed connector
      URL. It carries what a connector can't: a chat version of the grill
      (today's skills run `ddev drush`) and, for the library, a `/library`
      persona. The server instructions already say when to use the tools,
      so try the connector alone first.
- [ ] **Run `aim_personal` on a real site (ADR-0066).** Only tested on a test
      site, with no model call or real sign-in. Decide where a second site
      runs, then check a connector connects as uid 1, a fact saves and
      recalls, and what `aim:extract` does with the disabled scopes.
- [ ] **Move `skills/` to `.agents/skills/` (raised 2026-10-25).** The
      convention `ai`, `tool` and `mcp_server` already use (Marcus
      Johansson's talk: drupal.org's knowledge base detects
      `.agents/skills/<name>/SKILL.md` and lists them per module). Repoint
      the site's `.claude/skills/` symlinks and the doc links to `skills/`.
- [ ] **A `create-aim-scope-type` skill (raised 2026-10-25).** A
      maintainer "extend it" skill, like `ai`'s `create-guardrail-plugin`:
      scaffold an `AimScopeTypeInterface` plugin in a module plus an
      `aim_scope` YAML naming it, with the traps (`setProvider()` and a
      `hook_install()` for each base field, the `plugin` property and its
      `PluginExists` constraint, `settings` typed `ignore`). Model it on
      core's `AimScopeEntity` (ADR-0063).
- [ ] **Skill chain: grill, then recipe.** The grill writes site memory; a
      recipe-building skill reads it and proposes a Recipe. ADR-0035's gate
      applies (dry-run and human review before any apply). Own ADR.
- [ ] **Re-check what the personas assume the assistant can see** (a
      signed-in member only gets facts through `view site aim facts`;
      `aim_literal` needs only `view literals` since 2026-10-10), and
      the `aim-discovery` skill.

## Recipes (raised 2026-09-27)

- [ ] **Showcase (no date).** aim doing a handful of different things
      (chat recall and save, scopes, the review gate, MCP from a remote
      client), backed by literals, plus what literals does on its own
      (finder, token replacement). The recipe README's "Running the demo"
      questions and whether the site needs a front page fold into this.

## Ingestion

- [ ] Chunking for `aim:extract` and the ingest form: today the whole file
      goes into one extraction prompt (`AimRememberService::extractFacts()`),
      so a file larger than the chat model's context fails. Split on
      paragraph/heading boundaries with a small overlap, extract per chunk,
      then let consolidation dedupe across chunks. A small local extractor
      has a much smaller window, so chunk size should be per model
      (see `adr/model-call-budget.md`).

## Decision models (ADR-0021 open questions and addenda, ADR-0037)

Reasoning, results and open questions are in
[ADR-0021](adr/0021-jev-typed-decision-provider.md) and
[ADR-0037](adr/resolved/0037-transient-source-passages-for-grounding.md);
only work to do is listed here.

- [ ] **ADR-0021 open questions.** Pass bar before the next re-scoring;
      retention/training policy of the hosted decision host (blocks real
      data); attach a guardrail set to a Decision call and verify the
      built-in length/regex plugins run for it (then a separate set, not
      `aim_write_guardrails`). aim's `composer.json` requires `drupal/ai`
      `^1.6` since 2026-10-30 (the Decision API); until 1.6.0 is tagged a
      site needs `1.6.x-dev` (still untagged 2026-11-26).
- [ ] **Per-model thresholds and editable question text** for the decision
      backend (ADR-0021 decision 5; text hardcoded in `AimConsolidationService` and
      `AimGroundingChecker`).
      Limits: `tev1` input ~2,050 tokens, Ollama max 26 options. Optional:
      per-activity `concurrency` (nice-to-have; only a bulk backfill is slow).
- [ ] **Trust follow-ups** (ADR-0065): reason column on the facts list;
      end-of-session summary for the chat path (ADR-0029); `review own aim
      facts` (owner check in the `trust` operation of
      `AimFactAccessControlHandler`).
- [ ] **Settings form: say what is optional (raised 2026-10-22).** The
      Models tab's grounding fieldset should say the check is optional (off
      by default; trust then comes from the writer's permission alone) and needs a
      provider with the `decision` operation (no chat path, ADR-0037).
      Consolidation and the verifier keep their chat option: it is the
      baseline any chat provider can run. A decision model is faster and
      gives a calibrated probability; on the 2026-11-18 sets it was not
      more accurate than a frontier chat model (adr/model-call-budget.md,
      "Accuracy").
- [ ] **Grounded and time checks on the chat backend (raised
      2026-11-18).** Both run on a decision model only, so a chat-only site
      has neither. Through `ChatBackend` on amazeeio `chat` they scored
      about as well as the decision model (adr/model-call-budget.md,
      "Accuracy"), chat leaning to false holds. Wire
      `AimGroundingChecker` to the backend `activities.grounding.backend`
      names, offer chat on the form, and calibrate the threshold per chat
      model (its probability is self-reported). Measure a small local chat
      model before calling it a sovereign option.
- [ ] **Grounded check follow-ups** (per-model question text is in the
      item above): `ingest_max_chars` and a passage limit for the decision call (untested
      above ~1,000 words); MCP `source_text` is only as verbatim as the
      calling agent.
- [ ] **Eval work** (none built beyond the sets in `aim_benchmark/scripts/`):
      classifyPair gold set (15-25 pairs per verb, hard negatives, human
      labels); harder UPDATE/NOOP pairs; verifyMerge set from mutated good
      merges; `decision-eval.php` gaining the `gate`, `drift` and
      `merges-split` tasks, a confusion matrix by confidence bucket and a
      cost-weighted threshold sweep (a wrong UPDATE loses data, a missed
      merge is cheap); runs grouped by `setRunId()`. `decision-eval.php`
      runs either backend since 2026-11-18 (`AIM_EVAL_BACKEND=chat`).
- [ ] **Grow the hard merge set (raised 2026-11-01).** The verifier's two
      misses on `decision-eval-merges-hard.json` were a dropped limit ("up
      to 4 hours" to "4 hours", 0.84) and an invented link ("because",
      0.80); add 10-20 more of each kind (limits: up to, at least, only,
      most; links: because, so, unless), written without first scoring
      them, then re-check the 0.9 verifier and the grounded check on
      merges. Also check the pairs set has unrelated pairs the classifier
      must call ADD: both misses merged facts about different things. A
      bulk ingest of hundreds of facts does not replace this (nobody knows
      which of its merges are faithful), but its UPDATE merges, labeled by
      hand, are good real cases to add.
- [ ] **`drush aim:calibrate`** (ADR-0019): labeled queries in, answerable /
      near-topic / off-topic distance distributions and gap out, suggesting
      a `recall_max_distance`. Role and case scope never measured.
- [ ] **Length cap on `text`** (proposed 500 characters, longest real fact
      214): a field constraint plus an extractor prompt hint.
- [ ] **Atomic extraction.** Check the extraction prompt asks for one claim
      per fact; a compound fact makes a later update a partial overwrite.
- [ ] **Decision-model rerank of recall results** (ADR-0036, pinned): widen the cutoff,
      have the model filter the top N, for paraphrase misses. Measure on
      the known misses first; it sends fact text to the model.
- [ ] **subq as decision host: open points** (history in ADR-0021's
      2026-10-19 addendum). Thresholds (0.9 verifier, 0.7 grounding)
      re-measured on `subq-snap-1.2` 2026-11-12; harder pairs unmeasured; subq retention and training
      policy unread (synthetic data only); the `/models` shape fix in
      `TypeSafeAiClient::listModels()` is a local patch that `composer
      update` overwrites (upstream handoff); `tokens_output` reads 0 on
      subq decision calls (expected, ignore in cost reads). Switching back
      is `host` plus three `activities.*.model` values, then `config:export`.
- [ ] **Check the facts View on data with retired facts** (the update hooks
      that touched it were removed; they had only run against empty data).
- [ ] Verify the decision endpoint reports token usage live and the Anthropic key in watchdog
      is rotated and cleared; run
      `ai_provider_typesafeai/tests/check-decision-api.php` (offline class
      check, never run).

## Case scope (raised 2026-10-29)

- [ ] **Decide [ADR-0068](adr/0068-case-entity-module.md)** (cases as
      entities in an optional `aim_case` module: end date, closing,
      typo refusal). With the module, its point 4 covers the subject
      constraint below; the string-only form stays core's.

- [ ] **Case subject constraint.** Since `AimScopeCase::resolveSubject()`
      took case names (2026-10-29), two callers naming a case the same
      silently join one case, and a mistyped ID silently starts a new one.
      Add a field constraint on `subject` (not a presave exception: that
      is a 500 on the add form, see `AimHooks`' docblock), through a new
      scope plugin validation method the constraint calls:
      - a subject that exactly matches an existing case ID adds to it, as
        now;
      - anything else asks for a new case, and fails if its resolved ID is
        taken ("case `case-site-redesign` already exists, pass that ID to
        add to it");
      - a subject shaped like a minted ID (prefix + 8 hex) that matches no
        case fails ("no case `case-7f1c595e`"), since it is almost
        certainly a typo;
      - the error suggests the nearest existing case ID ("did you mean
        ...?"), only to a caller with `view case aim facts`.

      A mistyped *named* ID still gets through. A case listing tool stays
      parked (BACKLOG.md's "Case picker widget") until that happens in
      use; note that BACKLOG's leak argument is weaker than it reads -
      case view access is the flat permission alone today
      (`checkViewAccess()` is neutral), so a listing gated on it shows
      nothing that recall doesn't.

## Governance

- [ ] **Record who trusted a fact (raised 2026-10-11; deferred 2026-10-19 to
      before real data, with ADR-0056; add a `trust_basis` field too:
      reviewer, writer's permission or grounded demotion, per ADR-0065).** Add `trusted_by`
      (user reference) and `trusted_at` (timestamp) base fields, set by the
      Trust/Untrust actions, the edit form and the grounded check (its
      service account). `uid` cannot stand in: it is the author, often a
      service account, and the reviewer is meant to be someone else
      (ADR-0002 addendum skipped this on purpose). Answers "who approved
      this?", the first audit question an enterprise buyer asks. Add a
      code-set `channel` field with them (`chat`, `mcp`, `ingest`, `drush`,
      `consolidation`; also on the audit log line): `source` is typed by
      the caller on Drush and the ingest form, so today nothing shows that
      a fact by uid 5 came from a shell caller naming uid 5 with `--uid`
      (ADR-0065 decision 2) rather than from user 5.

## Queue processing (ADR-0031)

- [ ] Build the opt-in cron fallback for `aim_consolidate`
      ([ADR-0031](adr/0031-cron-fallback-for-queue-processing.md)):
      `consolidate_on_cron`/`cron_time` settings, `hook_queue_info_alter`,
      `aim:status` warning, then amend CLAUDE.md decision 4, README.md and
      DEVELOPING.md's "never `hook_cron`" wording. This site needs neither:
      the host crontab runs `drush cron` and `queue:run aim_consolidate`
      hourly (found 2026-10-30; it explains the 2026-10-19 "unknown drain").
