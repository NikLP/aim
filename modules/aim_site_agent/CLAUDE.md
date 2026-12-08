# CLAUDE.md — AIM Site Agent

Glue between `aim_tool`'s tools and the `site_agent` chat. Part of the
[aim](../../CLAUDE.md) project - see the root module's CLAUDE.md for
environment, architecture decisions, and the code-style/git rules shared
across all of `aim`'s submodules; this file only covers what is specific
to `aim_site_agent`.

## What lives here

- `aim_site_agent.site_agent_tools.yml` - Site Agent's classification of
  each aim tool (`aim_remember` is `content_write`, the rest `read`). Site
  Agent reads every enabled module's file, so it need not sit beside the
  tools. An unclassified tool counts as a destructive config write.
- `config/optional/site_agent.toolset.memory.yml` - the Memory toolset:
  its prompt, and the reads (`aim_brief`, `aim_recall`) pre-approved with
  `aim_remember` on `always`. No `aim_literal`: recall returns exact
  values itself, and Site Agent's model never chose the second tool
  ([ADR-0061](../../adr/0061-how-aim-uses-literals.md)'s addendum; the
  tool keeps its classification for a site that adds it). Optional
  config, so a site that already has a `memory` toolset keeps its own: a
  changed prompt or entry list reaches an existing site only by hand
  (`drush cset` or the toolset form).
- `src/Hook/AimSiteAgentHooks.php` +
  `templates/site-agent-card--aim-remember.html.twig` - the approval card
  of an `aim_remember` call renders with this suggestion of
  `site_agent_card`: each fact's text as a heading and one line of scope,
  subject (or the account a user fact is about), scope fields and expiry
  (flagged when already past or not a date, read by `aim.remember` as the
  save will read it), with `source_text` in place of the tool description written for the
  model. The same class's `hook_preprocess_site_agent_items_result_card()`
  trims an `aim_remember` result card to its facts (Site Agent also lists
  the `ai_log` rows written during the call) and labels each trusted or
  waiting for review instead of "Published"; it renders with
  `templates/site-agent-items-result-card--aim-remember.html.twig`. See
  [DEVELOPING.md](DEVELOPING.md).
- `src/Prompt/MemorySection.php` (tagged `site_agent.prompt_section` in
  `aim_site_agent.services.yml`) - a `## Memory: live values` section in
  Site Agent's system prompt, only when a toolset holds an `aim_tool`
  tool (today: the date). **Values only**: anything that can be written
  once goes in the toolset prompt, which names this section by its
  heading. See [DEVELOPING.md](DEVELOPING.md).
- Slash commands (`/brief`, `/review`, `/clear`): `src/Hook/AimSiteAgentCommandHooks.php`
  lists them, `js/commands.js` runs them in the browser,
  `src/Controller/CommandController.php` returns a command's card
  (`templates/aim-site-agent-facts-card.html.twig`). **Never sent to the
  model.** The script leans on Site Agent internals, so recheck it in a
  browser after each Site Agent update. See [DEVELOPING.md](DEVELOPING.md).
- Trust and Retire on `/review`'s card: the same template, script and
  `FactController`, running aim's action plugins. Those don't check access:
  **the routes do**, with the fact's `trust` and `retire` operations. See
  [DEVELOPING.md](DEVELOPING.md).
- The Edit button on a fact (the result card only; `/brief` is for reading):
  `templates/aim-site-agent-fact.html.twig`, `js/facts.js` and
  `src/Controller/FactController.php`. Wording only, on the fact's `update`
  access. **Edit the stored text, never the card's**: the card's has
  literal tokens replaced. See [DEVELOPING.md](DEVELOPING.md).

What stays in `aim_tool`: `AimRemember::CALLERS` maps the `site_agent`
invoker to the `site_agent:aim_remember` source by ID, with no dependency,
and its test is `aim_tool`'s `AimToolPermissionsTest`; and
`AimRemember::PERSON_APPROVED` skips the grounded check for a call a person
approved on the card ([ADR-0067](../../adr/0067-person-approved-calls-skip-grounding.md),
needs this site's Site Agent patch until upstream ships it); see
[aim_tool's CLAUDE.md](../aim_tool/CLAUDE.md) for why it is not an alter
hook.
