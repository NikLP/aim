# AIM Site Agent

Puts AIM memory in [Site Agent](https://www.drupal.org/project/site_agent)'s
chat. Part of [AIM](../../README.md).

- **A Memory toolset** for the chat: recall (which also returns exact
  values such as phone numbers, with the Literals finder) and brief run
  without asking; every save waits for the person's approval.
- **Approval cards that list the facts.** A save's card shows each fact as
  a heading, with one line under it naming its scope, who or what it is
  about and when it expires, and the words the facts came from at the top.
  Approve or reject covers the whole save: to drop a fact, reject with a
  reason saying which, and the assistant offers the rest again.
- **Today's date in the chat's instructions**, kept current by the
  module, so dates in saved facts and when they expire are worked out
  from the right day.
- **Slash commands** that run without the assistant: type `/` in the
  message field. `/brief` shows the newest facts about the site, your
  roles, you and ongoing work (needs the `recall aim facts` permission,
  and shows only facts you may view); `/review` shows the oldest facts
  waiting for review, with Trust and Retire buttons (needs `review aim
  facts`, plus view and trust for at least one scope, as the review page
  does); `/clear` starts a new chat. The
  assistant doesn't see a command or its card, a mistyped command
  isn't sent, and a card is gone when the page reloads.
- **An Edit button on each fact** on the card shown after a save, for
  people with `administer aim`. It corrects the wording and keeps the old
  wording as a revision. If what is true has changed, save a new
  fact instead and retire the old one. The assistant isn't told about an
  edit; it gets the new wording the next time it recalls the fact.
- **What each aim tool does**, so Site Agent knows which calls only read.

## Requirements

`aim_tool` and `drupal/site_agent` (`composer require drupal/site_agent`
first: aim's own composer.json only suggests it).

## Setup

`drush en aim_site_agent`. The Memory toolset is installed if no toolset
named `memory` exists yet; edit it at Configuration > AI > Site Agent.
For a memory-only console (Site Agent's own toolsets off, its settings
set), apply the [`aim_console`](../../recipes/aim_console/README.md)
recipe instead.
