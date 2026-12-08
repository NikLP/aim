# AIM Site Agent - Developer Reference

Mechanism detail and gotchas for `aim_site_agent`. Pitch/requirements in
[README.md](README.md), operating rules in [CLAUDE.md](CLAUDE.md), root
module reference in [../../DEVELOPING.md](../../DEVELOPING.md).

## The `aim_remember` approval card

Site Agent renders cards on the server (`site_agent_card`, built by
`CardBuilder` from the stored call), so the usual theme layer applies.
`AimSiteAgentHooks` adds the suggestion `site_agent_card__aim_remember`
for `tool_id` `aim_remember`, registers it in `hook_theme()` with
`base hook: site_agent_card` (so site_agent's own preprocess still runs),
and fills `facts` and `description` in `hook_preprocess_site_agent_card()`
from the record's arguments.

- **Keep the template's hooks for `chat.js`.** Approve and Reject work
  through `data-site-agent-card`, `data-record`, `data-hash`,
  `data-approve-url`, `data-reject-url`, `data-site-agent-card-actions`,
  `data-site-agent-decision` and `data-site-agent-reason`. Copy them from
  site_agent's `site-agent-card.html.twig` when it changes.
- **Looks only.** The decision is bound to the payload hash and the runner
  runs the stored payload, so the card cannot approve some facts and not
  others. Per-fact approval would need site_agent to re-hash an edited
  payload: an upstream feature, not something a template can do.
- **Rendered in the front-end theme.** The card comes back from
  `/site-agent/threads/{id}/turn`, not an admin route; a module template
  sidesteps which theme that is.
- The same template draws a decided card in a reopened chat ("Approved."
  or "Rejected." in place of the buttons).

## The `aim_remember` result card

`aim_remember`'s classification names no `changes` (Site Agent's
`changes` needs an `entity_type` input, which the tool has none of), so
Site Agent's `EntityWriteCollector` records every content entity saved
while the call runs. That includes the `ai_log` rows `ai_logging` writes
for the grounding and time checks (`ai_log` is not an internal entity
type), and the items card calls an entity with no published state
"Published". `hook_preprocess_site_agent_items_result_card()` fixes both
for an `aim_remember` record: only `aim_fact` items stay, the heading
counts facts, and the draft rows, versions and Publish are dropped (a fact
has nothing to publish). Site Agent has no hook for either yet; upstream
ask in TODO.md.

The card renders with the suggestion
`site_agent_items_result_card__aim_remember`, because Site Agent's item
template has no place for a button. Each fact shows its full text (literal
tokens replaced), ID, scope, and "Trusted" or "Waiting for review", with
Edit (below) and, for an account with `administer aim`, View (a fact's
page is its edit form). Keep the template's `data-site-agent-*`,
`data-record` and `data-target` in step with Site Agent's
`site-agent-items-result-card.html.twig` and `site-agent-card-item.html.twig`.

Tests: `tests/src/Unit/AimSiteAgentCardTest.php` (suggestion, the facts
and their detail line, other cards left alone, the result card).

## Slash commands

`AimSiteAgentCommandHooks::commands()` is the fixed list, passed to
`js/commands.js` through `drupalSettings.aimSiteAgent.commands` when the
chat page renders. A command is offered when the person may access its
route. One with a `url` adds the card that URL returns (`{"html": ...}`,
one root element); one without is handled by name in the script's `run()`.

Site Agent has no command API. What the script relies on:

- **Capture-phase listeners** for `keydown` and `submit` on
  `[data-site-agent-chat]`, which run before the chat's own on the field
  and form. Only an exact command, one picked in the menu, or a lone
  `/word` that is no command is caught. The last is taken for a typo: the
  menu says "No such command" and the text stays. Anything else, such as
  `/node/5` or `/brief site`, goes to the model.
- **`element.siteAgentChat`**: `input`, `form`, `busy`, `thread`,
  `newLink` (`/clear` clicks it), `addCard()`, `addNotice()`, `messages`,
  `scroller` and `empty`.
- **No thread is started.** In a new chat the script only leaves the
  centered layout (`is-empty`), so commands don't fill the history with
  empty chats. Cards aren't in the transcript: a reload drops them.

`/brief` reads `AimRecallService::recent()` (trusted, live, viewable
facts, 5 per scope; own roles and own account only), not `aim_brief`'s
output, which is written for the model.

Tests: `tests/src/Kernel/CommandsTest.php` (access, what the card shows).
The script has no automated test.

## Reviewing facts on a card

`/review` lists what the review page (`/aim/review`) does: untrusted, live
facts in scopes the person may view and trust (`canReview()`), from
`AimRecallService::waiting()`, oldest first, 5 per scope. Unlike the page it
replaces literal tokens, leaves out a fact naming a literal the person can't
read, and leaves out expired facts not swept yet. A line counts the waiting
facts not shown and links to the page.

Trust and Retire post to `/aim/site-agent/facts/{aim_fact}/trust` and
`/retire` (CSRF header token; the fact's `trust` or `retire` access) with the
`revision` on the card, and run the `aim_fact_trust` or `aim_fact_retire`
action, which saves and writes the audit line. An `error` comes back as 409
when the fact is already trusted or retired, or its wording has changed, so
an old card can't undo another reviewer's decision.

`js/facts.js` asks before retiring, with the focus on Cancel. The result
replaces the buttons and takes the focus, so Tab goes on to the next fact. A
saved-fact card in the same chat keeps saying "Waiting for review".

Tests: `tests/src/Kernel/ReviewTest.php` (who is offered it, what is listed,
both actions, refusals). The script has no automated test.

## Editing a fact on a card

`/brief`, `/review` and the result card all draw a fact with
`templates/aim-site-agent-fact.html.twig`, but only the result card passes
an `edit_url`: `/brief` is for reading, and `/review` is for deciding. The Edit button is for wording
only: the same fact, a new revision
([ADR-0064](../../adr/resolved/0064-revisions-for-fact-edits.md)). It shows
when `FactController::editUrl()` returns a URL: `update` access on the fact
(`administer aim`), and not retired. `js/facts.js` opens the box in the
card; the model sees neither the edit nor the new wording until it recalls
the fact again.

Both routes are `/aim/site-agent/facts/{aim_fact}/text`:

- **GET** returns the stored text and its revision ID. The card's own text
  has `[literal:key]` tokens replaced, so saving that would write the
  values into the fact.
- **POST** (CSRF header token) takes `text` and `revision`, saves through
  `AimMemoryManager::saveFact()` (which validates, so the guardrails run)
  and returns the text to show, which the script puts on every card with
  that fact. Unchanged text saves nothing. An `error` comes back as 409
  when the fact's text has a newer revision or the fact is retired, and as
  422 when the text is empty or refused.

A save writes an audit line; a refused one writes a warning without the
text.

Tests: `tests/src/Kernel/FactEditTest.php` (access, tokens, the revision,
refusals). `js/facts.js` has no automated test.

## The memory section of the system prompt

`MemorySection` (tagged `site_agent.prompt_section`) adds `## Memory:
live values` (`MemorySection::HEADING`), a list of values that can't be
written once: today, `- Today: Wednesday 2026-11-18 (site timezone)`, from
`AimRememberService::today()`, the date saves check `expires` and the
time check against. **Values only, no guidance**: how to use them is in
the toolset prompt, which names the section by its heading, so a site
rewords it there. A new live value is one more list line here; keep the
heading stable, or update the toolset prompt with it.

Site Agent builds the prompt before every model call, so the values are
never stale in its own chat, unlike `aim_brief`'s "Today is" line, which
arrives only if the model calls it and then stays in the history (the
toolset prompt says an earlier date may be from a previous day). A tool
definition can't carry them: Tool API caches definitions.

- **Only with aim's tools.** The section is empty unless a toolset in the
  thread holds a tool whose definition's provider is `aim_tool`, so a
  thread with no memory tools gets nothing.
- **Remote clients get it too**, in their instructions, read once when
  they connect: a session that outlives midnight keeps the old date
  until it reconnects (a past `expires` is still refused on save, naming
  today). MCP has no message to resend instructions.
- **Date only, no time of day**, so the prompt changes once a day.
- **Nothing about the person** (roles, where their saves start trusted):
  each call would send it to the model; the brief is the place, if any.

Tests: `tests/src/Unit/MemorySectionTest.php`.
