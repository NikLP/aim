# AIM Chatbot

A chat assistant on AIM memory: an `ai_agents` agent that answers from
recalled facts with `aim_tool`'s shared recall tool. It is read-only: it
saves nothing unless a site [opts in](#letting-chat-save-facts). Part of [AIM](../../README.md) - see the root module for
the overall pitch.

## What it ships

- The `ai_agents.ai_agent.aim_chatbot` agent, using `aim_tool`'s
  `aim_recall` (5 results) through `tool_ai_connector` - the same tool MCP
  callers use.
- An assistant (`ai_assistant_api.ai_assistant.aim_assistant`) for a
  chat block to use. No block ships here: place an AI DeepChat block and
  pick this assistant (the `aim_demo_library` recipe places one).

What chat can read is set by the visitor's permissions: give a
chat-facing role `recall aim facts` and the `view` permissions of the
scopes it should reach (the demo: `site` only). See
[ADR-0062](../../adr/resolved/0062-chat-on-the-shared-tools.md).

## Letting chat save facts

Facts normally come in through Site Agent, MCP, the ingest form or Drush.
To let visitors add them in chat too:

1. Add the `aim_remember` tool to the `aim_chatbot` agent.
2. Add when to save to the agent's system prompt; nothing needs removing.
   Without it the agent saves at the first mention, and may save the same
   thing twice. Asking the visitor to confirm first works best, but models
   sometimes save before the answer.
3. Turn on the assistant's session history, so it can see the confirmation.
4. Give the role `remember aim facts` and `create {scope} aim facts`.

A visitor's fact waits for staff review unless their role may trust facts
in that scope ([ADR-0065](../../adr/resolved/0065-permissions-are-trust.md)),
so somebody has to work through that queue. The agent is not told today's
date, so "until Friday" may be saved without an end date.

## Requirements

- `aim` (this module's parent, with its `site` scope enabled), `aim_tool`
- `drupal/ai`'s `ai_agents`, `ai_assistant_api`, `ai_chatbot` submodules
- `drupal/tool`'s `tool_ai_connector`

## Getting started

1. Enable `aim` and `aim_chatbot`.
2. Configure a default AI provider (see [aim's DEVELOPING.md](../../DEVELOPING.md)'s
   "Setting up vector search" and "AI provider configuration" sections).
3. Visit the site with the demo chat block placed, or build your own
   `ai_agents` agent using `tool:aim_recall`.

Full mechanism and gotchas: [DEVELOPING.md](DEVELOPING.md). Decision
record: [ADR-0062](../../adr/resolved/0062-chat-on-the-shared-tools.md)
(superseding [ADR-0008](../../adr/resolved/0008-chatbot-integration-mechanism.md)).
