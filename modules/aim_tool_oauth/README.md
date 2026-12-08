# AIM Tool OAuth

Requires an OAuth2 access token with `aim`-specific scopes for remote MCP
callers of [aim_tool](../aim_tool/README.md)'s `aim_remember`/
`aim_recall`. Closes the gap `aim_tool`/`mcp_server_tool_bridge` leave
open for a client with no Drupal session (Claude.ai/Claude Desktop
connector, or any headless caller). Part of [AIM](../../README.md).

Existing cookie/session access to `aim_tool` is untouched - `oauth2` is
appended to `mcp_server.handle`'s `_auth`, not swapped in.

## Requirements

- `aim_tool`
- `drupal/mcp_server_tool_bridge:^1.0.0-beta2` + `drupal/mcp_server:^2.0.0-beta3`
  + core's `serialization`. Composer cannot require these per submodule, so
  they are only `suggest`ed by the `aim` package: run
  `composer require drupal/mcp_server_tool_bridge drupal/mcp_server` (plus the
  OAuth packages below) **before** `drush en aim_tool_oauth`. This module
  ships the `mcp_tool_config` entities that expose `aim_recall`,
  `aim_brief` and `aim_remember` over MCP, so MCP is on exactly when it
  is enabled. `aim_literal` is not shipped: `aim_recall` returns exact
  values itself (see [aim_tool's README](../aim_tool/README.md)). It also adds aim's usage notes and scope guide to the MCP
  server instructions a client receives on connecting (after any text the
  site sets in `mcp_server.settings`). See [aim_tool's DEVELOPING.md](../aim_tool/DEVELOPING.md) for
  the version-constraint reasoning.
- `drupal/simple_oauth` + `e0ipso/simple_oauth_21` (OAuth 2.1: PKCE, RFC
  9728 discovery metadata, dynamic client registration - **Packagist-only
  under `e0ipso/`, not a drupal.org project**) + `drupal/mcp_server_oauth`
  (`^1.0@alpha`)
- A key pair for `simple_oauth` (`simple-oauth:generate-keys`)
- Real HTTPS reachable by the client (a cloud connector can't reach a
  local DDEV hostname/self-signed cert)

## Getting started

Full setup runbook (dependency chain, composer gotcha, key generation,
HTTPS exposure, client registration) is in
[DEVELOPING.md](DEVELOPING.md#setup) - follow it in order, it's fiddly.
Enabling the modules is only step 1: until the keys are set, every OAuth
request fails with "You need to set the OAuth2 private key".

A token can do in AIM what its user can, and nothing else on the site. To
let a role connect, grant it `access mcp server`, `grant simple_oauth codes`
and the AIM permissions it should have; see
[DEVELOPING.md](DEVELOPING.md#what-a-token-can-do).

The client saves as the person who connected it. If they may trust facts in
a scope, what the client saves there skips review too. To have its facts
reviewed, connect it with an account that has no trust permission.

Decision record: [ADR-0013](../../adr/resolved/0013-mcp-tool-exposure.md)'s OAuth
addendum.
