# AIM Tool OAuth - Developer Reference

Full setup runbook and gotchas for `aim_tool_oauth`. Pitch/requirements
in [README.md](README.md), operating rules in [CLAUDE.md](CLAUDE.md),
root module reference in [../../DEVELOPING.md](../../DEVELOPING.md).

---

## Mechanism

Closes the gap `aim_tool`/`mcp_server_tool_bridge` leave open: a remote
MCP client with no Drupal session (Claude.ai/Claude Desktop connector, or
any headless caller) authenticates via OAuth2 instead of a logged-in
browser session. Existing cookie/session access is untouched - `oauth2`
is appended to `mcp_server.handle`'s `_auth`, not swapped in. Full detail
in [ADR-0013](../../adr/resolved/0013-mcp-tool-exposure.md)'s OAuth addendum.

**Dependency chain:** `drupal/simple_oauth` (OAuth2 authorization server)
+ `e0ipso/simple_oauth_21` (OAuth 2.1: PKCE, RFC 9728 discovery metadata,
dynamic client registration - **Packagist-only under `e0ipso/`, not a
drupal.org project**; `drupal/simple_oauth_21` does not exist) +
`drupal/mcp_server_oauth` (`^1.0@alpha`).

**Composer gotcha:** `mcp_server_oauth`'s own `composer.json` requires
`drupal/simple_oauth_client_registration` and
`drupal/simple_oauth_server_metadata` as if they were separate
drupal.org packages - they're Drupal module names bundled *inside*
`e0ipso/simple_oauth_21`, not separate Composer packages at all. A plain
`composer require drupal/mcp_server_oauth` fails until the site's own
`composer.json` adds a `"provide"` block naming both (version matching
whatever `e0ipso/simple_oauth_21` resolves to):

```json
"provide": {
    "drupal/simple_oauth_client_registration": "1.13.0",
    "drupal/simple_oauth_server_metadata": "1.13.0"
}
```

Root `composer.json` only - a site-level workaround for an upstream bug,
not something `aim`'s own `composer.json` should carry (it just
`suggest`s `mcp_server_oauth` plain).

## Setup

1. Enable the OAuth stack (`simple_oauth`, `simple_oauth_21`,
   `simple_oauth_server_metadata`, `simple_oauth_client_registration`,
   `simple_oauth_pkce`, `consumers`, `mcp_server_oauth`), then
   `aim_tool_oauth`:

   ```bash
   drush en tool mcp_server mcp_server_tool_bridge consumers simple_oauth simple_oauth_21 simple_oauth_server_metadata simple_oauth_client_registration simple_oauth_pkce mcp_server_oauth aim_tool_oauth -y
   ```

   Use Drush: the modules page refuses a `tool` dev checkout (`1.0.x-dev`
   has no version string) against `mcp_server_tool_bridge`'s
   `tool >=1.0.0-beta12`, and Drush does not enforce the constraint.

2. Generate a key pair outside the docroot:
   `vendor/bin/drush simple-oauth:generate-keys <path>` (this site uses
   `keys/` at repo root, sibling to `web/`, already gitignored; the keys
   survive a site reinstall, so after one only the config needs setting).
   `simple_oauth.settings`'s `public_key`/`private_key` must point at it
   (config only: the settings page at `/admin/config/people/simple_oauth`
   does not show them):
   `drush cset simple_oauth.settings public_key <path>/public.key -y`, and
   the same for `private_key`.
3. Clear `registration_endpoint`:
   `drush cset simple_oauth_server_metadata.settings registration_endpoint '' -y`.
   `simple_oauth_server_metadata`'s install hook stores it as an absolute
   URL built from the host it ran on, so enabling it from Drush stores
   `https://<ddev host>/oauth/register` and discovery hands remote clients
   an unreachable registration URL. Empty means the route is found from
   each request's host (hit 2026-10-23 on a fresh install).
4. Confirm `aim_tool_oauth`'s shipped config took: two `oauth2_scope`
   entities (`aim:remember`, `aim:recall`) with `granularity_id:
   aim` set (see "What a token can do"). A
   scope with no granularity crashes `Oauth2ScopeProvider::
   getPermissions()` the moment a real client completes the flow -
   surfaces client-side as a generic "couldn't connect", not a
   scope/permission error. Check `drush watchdog:show` for
   `AssertionError: assert($granularity instanceof
   ScopeGranularityInterface)` if this regresses.
5. Expose the site over real HTTPS to the client - DDEV's local hostname
   and self-signed cert can't be reached/trusted by a cloud-hosted
   connector. This site uses Tailscale Funnel: `tailscale funnel --bg
   https+insecure://127.0.0.1:443` (must target the router's **HTTPS**
   entrypoint - the HTTP one produces `http://` discovery URLs even
   though Funnel terminated real TLS on the public side, since Traefik
   sets `X-Forwarded-Proto` per-entrypoint) plus `.ddev/config.yaml`'s
   `additional_fqdns` set to the Funnel hostname. `ddev-router`'s port 80
   and 443 are shared global infrastructure, not per-project - don't
   point Funnel at DDEV's per-project ephemeral direct-access port
   (`ddev describe`'s `web:80 -> 127.0.0.1:NNNNN`, reassigned on every
   restart), and don't set `router_http_port` expecting it to pin a
   per-project value.
6. Register and connect a real client: confirm
   `/.well-known/oauth-protected-resource`,
   `/.well-known/oauth-protected-resource/mcp` (the endpoint's own
   document, whose `resource` is `/mcp`; the 401 challenge names it) and
   `/.well-known/oauth-authorization-server` all resolve, every endpoint
   (including `registration_endpoint`) comes back `https://`, and a real
   `POST /oauth/register` returns a genuine `client_id`.

## What a token can do

One endpoint and two scopes serve every user: a token can do in AIM what
its user can, and nothing else. `simple_oauth` limits a token to what its
scopes name AND what the user holds, so both shipped scopes use this
module's `aim` granularity (`src/Plugin/ScopeGranularity/Aim.php`), which
names everything the tools check:

| Scope | Permissions it can carry |
| --- | --- |
| `aim:recall` | `access mcp server`, `recall aim facts`, `view {scope} aim facts`, `view literals`, `view restricted literals`, `access content` (entity-scope facts follow access to their content) |
| `aim:remember` | `access mcp server`, `remember aim facts`, `create {scope} aim facts`, `trust {scope} aim facts`, `review aim facts` |

Both also carry the user's non-admin roles, which the user scope's role
visibility and `aim_brief`'s role facts read.

To let a role use aim over MCP, grant it `access mcp server`,
`grant simple_oauth codes` (the consent screen refuses without it) and the
aim permissions it should have. No OAuth scope per role is needed.

- **A fixed list, not all the user's permissions**: `simple_oauth` accepts
  a token on every route, not only `/mcp`. A new permission check in a tool
  needs its permission added to the plugin, or it fails over MCP only.
- **Admins are limited to the list too**, uid 1 excepted (`simple_oauth`
  lets a token uid 1 authorized keep everything). Admin roles are left off
  the token because one that carries an admin role gets every permission,
  so `aim_brief` does not list an admin role's facts over MCP.
- **`administer aim`, `edit literals` and `administer literals` are not
  carried.** A user who relies on one of those instead of the create, view
  or trust permissions has less over MCP than on the site.
- **Never enable the client credentials grant on these scopes**: such a
  token has no user to limit it, so it would get the whole list.
- A tool call without the tool's scope is refused with a 403 and JSON-RPC
  -32002 "Insufficient scope".
- Tests: `AimGranularityTest`. For a real sign-in, `scripts/mcp-retest.mjs`
  with a throwaway user from `scripts/mcp-retest-user.php` (last run
  2026-12-08 as a content editor: connected, recalled and saved; a
  recall-only token could not save, and `/admin/content` refused both).
- Per-tool scope enforcement needs `mcp_server_oauth` 1.0.0-alpha3 or
  later. Since alpha3 (#3604069) it finds a tool's `mcp_tool_config`
  through the `mcpToolConfigId` that `mcp_server_tool_bridge` sets on each
  derived definition, not by parsing the `tool_api__` name; a bridge that
  stopped setting it would stop gating every tool. Check with
  `ddev drush php:eval` over `plugin.manager.mcp_server.tool`'s
  definitions (verified 2026-11-27: all four aim tools carry it).

## Gotchas

- `"You need to set the OAuth2 private key."` (a `server_error` from the
  OAuth endpoints) means the modules are enabled but Setup step 2 was
  skipped: `simple_oauth.settings` has no key paths. Generate and set
  them; nothing else is wrong.
- The OAuth admin form's "Required scopes" selector only offers scopes an
  already-enabled `mcp_tool_config` carries - empty with no free-text
  fallback on a fresh site. `aim_tool_oauth_install()` seeds this in code.
- Enabling a module whose `config/install` matches an existing config
  name throws `PreExistingConfigException` - don't hand-create
  `oauth2_scope` entities to inspect their shape before enabling
  `aim_tool_oauth`.
- The Funnel target is `tailscaled` process/session state, not
  `.ddev/config.yaml` - a host reboot or `tailscale` service restart
  drops it entirely. Check `tailscale funnel status` before
  re-diagnosing the OAuth chain if a connector registration fails.
