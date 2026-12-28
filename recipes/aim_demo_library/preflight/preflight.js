#!/usr/bin/env node
// A Node CLI script, not Drupal browser JS: checks run one after another on
// purpose, and Playwright's path comes from the environment.
/* eslint-disable no-await-in-loop, no-restricted-syntax, no-promise-executor-return */
// Demo pre-flight: exercises everything a live demo depends on, end to end,
// and cleans up after itself. Run it before going on stage:
//
//   cd <site root> && node <path to>/preflight.js
//
// A check that depends on how a chat model words its reply only warns: a new
// model may be right in other words. Warnings don't fail the run.
//
// Needs DDEV up, the site's configured AI providers reachable, and Playwright
// with a Chromium (set
// PLAYWRIGHT_PATH to the playwright package directory if it is not
// resolvable from here).
//
// The site's URL comes from DDEV (`ddev describe`). Pass --public-url=<url>
// (or PREFLIGHT_PUBLIC_URL) to also prove the site is reachable from outside,
// as a remote MCP client needs: the OAuth, MCP and chat widget checks then
// run against that URL instead of the local one. PREFLIGHT_LOCAL_URL
// overrides the DDEV URL. The questions and expected answers are in
// preflight.config.json beside this file; <site root>/demo/preflight.local.json
// may override them. AIM_SITE_ROOT overrides the site root (default: the
// current directory).
const { execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const http = require('http');
const path = require('path');

const root = path.resolve(process.env.AIM_SITE_ROOT || process.cwd());
const readJson = (file) =>
  fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : {};
const cfg = {
  chatQuestion: 'Who founded NeuralPulse Systems?',
  chatExpect: 'Thorne',
  mcpQuestion: 'Who founded NeuralPulse Systems?',
  mcpExpect: 'Thorne',
  noAnswer: 'Where can I park?',
  noAnswerExpect:
    "(don['’]t|do not) have|no information|not recorded|nothing recorded|(couldn['’]t|could not|can['’]t) find|not sure|don['’]t know",
  ...readJson(path.join(__dirname, 'preflight.config.json')),
  ...readJson(path.join(root, 'demo', 'preflight.local.json')),
  ...(process.env.PREFLIGHT_PUBLIC_URL
    ? { publicUrl: process.env.PREFLIGHT_PUBLIC_URL }
    : {}),
  ...(process.env.PREFLIGHT_LOCAL_URL
    ? { localUrl: process.env.PREFLIGHT_LOCAL_URL }
    : {}),
};
const publicArg = process.argv.find((a) => a.startsWith('--public-url='));
if (publicArg) cfg.publicUrl = publicArg.slice('--public-url='.length);
if (!cfg.localUrl) {
  try {
    cfg.localUrl = JSON.parse(
      execFileSync('ddev', ['describe', '-j'], {
        cwd: root,
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'ignore'],
      }),
    ).raw.primary_url;
  } catch (e) {
    console.error(
      'Could not read the site URL from DDEV (is it running?). Set PREFLIGHT_LOCAL_URL instead.',
    );
    process.exit(2);
  }
}
cfg.publicUrl = (cfg.publicUrl || '').replace(/\/+$/, '');
cfg.localUrl = cfg.localUrl.replace(/\/+$/, '');
// The URL the OAuth, MCP and widget checks use.
const siteUrl = cfg.publicUrl || cfg.localUrl;
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');

const CANARY = 'ZZPREFLIGHT';
const CALLBACK = 'http://127.0.0.1:8765/cb';
const results = [];
const b64 = (buf) =>
  buf
    .toString('base64')
    .replace(/\+/g, '-')
    .replace(/\//g, '_')
    .replace(/=+$/, '');
const drush = (...args) =>
  execFileSync('ddev', ['drush', ...args], {
    cwd: root,
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
  }).trim();
const php = (code) => drush('php:eval', code);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function check(name, fn) {
  const t = Date.now();
  const warnings = [];
  try {
    const detail = await fn((message) => warnings.push(message));
    results.push({ name, ok: true, warned: warnings.length > 0 });
    console.log(
      `${warnings.length ? 'WARN' : 'PASS'}  ${name} (${((Date.now() - t) / 1000).toFixed(1)}s)${detail ? ` - ${detail}` : ''}`,
    );
    warnings.forEach((w) => console.log(`      ${w}`));
  } catch (e) {
    results.push({ name, ok: false });
    console.log(
      `FAIL  ${name} (${((Date.now() - t) / 1000).toFixed(1)}s) - ${String(
        e.message || e,
      )
        .split('\n')[0]
        .slice(0, 220)}`,
    );
  }
}

async function getStatus(url) {
  const r = await fetch(url, {
    redirect: 'follow',
    signal: AbortSignal.timeout(20000),
  });
  return r.status;
}

// One MCP session over the site URL, JSON-RPC over Streamable HTTP.
function mcpClient(token) {
  let sid = null;
  let id = 0;
  return async function rpc(method, params, notify) {
    const headers = {
      'content-type': 'application/json',
      accept: 'application/json, text/event-stream',
      authorization: `Bearer ${token}`,
      'MCP-Protocol-Version': '2025-06-18',
    };
    if (sid) headers['Mcp-Session-Id'] = sid;
    const body = { jsonrpc: '2.0', method, params };
    if (!notify) body.id = ++id;
    const r = await fetch(`${siteUrl}/mcp`, {
      method: 'POST',
      headers,
      body: JSON.stringify(body),
      signal: AbortSignal.timeout(60000),
    });
    if (r.headers.get('mcp-session-id')) sid = r.headers.get('mcp-session-id');
    const text = await r.text();
    if (notify) return {};
    if ((r.headers.get('content-type') || '').includes('event-stream')) {
      const last = text
        .split('\n')
        .filter((l) => l.startsWith('data:'))
        .map((l) => l.slice(5).trim())
        .pop();
      return last ? JSON.parse(last) : { raw: text };
    }
    try {
      return JSON.parse(text);
    } catch {
      throw new Error(`HTTP ${r.status}: ${text.slice(0, 160)}`);
    }
  };
}

const toolText = (j) => {
  if (j.error)
    throw new Error(`MCP error: ${JSON.stringify(j.error).slice(0, 200)}`);
  if (j.result && j.result.isError)
    throw new Error(
      `tool error: ${JSON.stringify(j.result.content).slice(0, 200)}`,
    );
  return ((j.result && j.result.content) || []).map((c) => c.text).join('\n');
};

async function oauthToken(browser) {
  const reg = await (
    await fetch(`${siteUrl}/oauth/register`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({
        client_name: 'preflight',
        redirect_uris: [CALLBACK],
        grant_types: ['authorization_code', 'refresh_token'],
        response_types: ['code'],
        token_endpoint_auth_method: 'client_secret_post',
        scope: 'aim:recall aim:remember',
      }),
    })
  ).json();
  if (!reg.client_id)
    throw new Error(
      `client registration failed: ${JSON.stringify(reg).slice(0, 160)}`,
    );
  const verifier = b64(crypto.randomBytes(32));
  const challenge = b64(crypto.createHash('sha256').update(verifier).digest());
  let redirected = null;
  const srv = http
    .createServer((req, res) => {
      redirected = `http://127.0.0.1:8765${req.url}`;
      res.end('ok');
    })
    .listen(8765, '127.0.0.1');
  const ctx = await browser.newContext({ ignoreHTTPSErrors: !cfg.publicUrl });
  try {
    const page = await ctx.newPage();
    const link = drush('uli', `--uri=${siteUrl}`, '--no-browser')
      .split('\n')
      .pop();
    await page.goto(link);
    const login = page.locator('input#edit-submit');
    if (await login.count()) {
      await login.first().click();
      await page.waitForLoadState('networkidle');
    }
    await page
      .goto(
        `${siteUrl}/oauth/authorize?${new URLSearchParams({
          response_type: 'code',
          client_id: reg.client_id,
          redirect_uri: CALLBACK,
          scope: 'aim:recall aim:remember',
          state: 'pf',
          code_challenge: challenge,
          code_challenge_method: 'S256',
          resource: `${siteUrl}/`,
        }).toString()}`,
      )
      .catch(() => {});
    const allow = page.getByRole('button', { name: 'Allow' });
    if (await allow.count()) {
      await allow.click();
    }
    for (let i = 0; i < 20 && !redirected; i++) await sleep(250);
  } finally {
    await ctx.close();
    srv.close();
  }
  if (!redirected)
    throw new Error('no OAuth redirect captured (consent screen missing?)');
  const code = new URL(redirected).searchParams.get('code');
  if (!code)
    throw new Error(
      `no authorization code in redirect: ${redirected.slice(0, 120)}`,
    );
  const tok = await (
    await fetch(`${siteUrl}/oauth/token`, {
      method: 'POST',
      headers: { 'content-type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        grant_type: 'authorization_code',
        code,
        redirect_uri: CALLBACK,
        client_id: reg.client_id,
        client_secret: reg.client_secret,
        code_verifier: verifier,
      }),
    })
  ).json();
  if (!tok.access_token)
    throw new Error(
      `token exchange failed: ${JSON.stringify(tok).slice(0, 160)}`,
    );
  return tok.access_token;
}

async function askWidget(page, question) {
  const chat = page.locator('deep-chat').first();
  const input = chat.locator('#text-input');
  // The question and its reply each add a bubble; waiting for both keeps the
  // previous answer from being read as this one's.
  const before = await chat.locator('.message-bubble').count();
  await input.click();
  await page.keyboard.type(question);
  await page.keyboard.press('Enter');
  const t = Date.now();
  await page.waitForFunction(
    (wanted) => {
      const dc = document.querySelector('deep-chat');
      const b = dc &&
        dc.shadowRoot && [...dc.shadowRoot.querySelectorAll('.message-bubble')];
      if (!b || b.length < wanted) return false;
      const txt = b[b.length - 1].innerText.trim();
      return txt && !/^thinking/i.test(txt);
    },
    before + 2,
    { timeout: 90000 },
  );
  await sleep(600);
  const bubbles = await chat.locator('.message-bubble').allInnerTexts();
  return {
    text: bubbles[bubbles.length - 1].replace(/\s+/g, ' ').trim(),
    secs: (Date.now() - t) / 1000,
  };
}

(async () => {
  // Facts created during this run get an ID above this, however the
  // assistant words them, so cleanup does not depend on matching text.
  const startMax = Number(
    drush('sql:query', 'SELECT COALESCE(MAX(id), 0) FROM aim_fact'),
  );
  const startCount = Number(
    drush('sql:query', 'SELECT COUNT(*) FROM aim_fact'),
  );
  const browser = await chromium.launch();
  try {
    await check('site up (local)', async () => {
      const s = execFileSync(
        'curl',
        [
          '-sk',
          '-m',
          '20',
          '-o',
          '/dev/null',
          '-w',
          '%{http_code}',
          `${cfg.localUrl}/`,
        ],
        { encoding: 'utf8' },
      );
      if (s !== '200') throw new Error(`HTTP ${s}`);
    });
    if (cfg.publicUrl) {
      await check('site up (public URL)', async () => {
        const s = await getStatus(`${cfg.publicUrl}/`);
        if (s !== 200) throw new Error(`HTTP ${s}`);
        return cfg.publicUrl;
      });
    } else {
      console.log(
        'SKIP  site up (public URL) - none given; pass --public-url=<url> to check outside access',
      );
    }
    // One small call to each model the site is set to use, whichever they are:
    // finds a retired model, a blocked one or an unreachable provider.
    await check('configured models answer', async () => {
      const calls = JSON.parse(
        php(`
        $ai = \\Drupal::service('ai.provider');
        $settings = \\Drupal::service('aim.settings_reader');
        $engine = (string) \\Drupal::config('search_api.server.aim_vector')->get('backend_config.embeddings_engine');
        $todo = ['embeddings ' . $engine => ['embeddings', ...array_pad(explode('__', $engine, 2), 2, '')]];
        foreach (['chat', 'decision'] as $op) {
          $d = $ai->getDefaultProviderForOperationType($op) ?? [];
          if (!empty($d['provider_id']) && !empty($d['model_id'])) {
            $todo[$op . ' ' . $d['provider_id'] . '__' . $d['model_id']] = [$op, $d['provider_id'], $d['model_id']];
          }
        }
        foreach (['extraction', 'consolidation', 'verifier', 'grounding'] as $activity) {
          if ($m = $settings->getModelFor($activity)) {
            $todo[$m['backend'] . ' ' . $m['provider_id'] . '__' . $m['model_id']] = [$m['backend'], $m['provider_id'], $m['model_id']];
          }
        }
        $out = [];
        foreach ($todo as $label => [$op, $provider, $model]) {
          try {
            $p = $ai->createInstance($provider);
            if ($op === 'embeddings') {
              $size = count($p->embeddings('pre-flight', $model, ['aim_preflight'])->getNormalized());
              $row = \\Drupal::database()->query("SHOW COLUMNS FROM {aim_fact_vectors} LIKE 'embedding'")->fetchAssoc();
              $column = preg_match('/vector\\((\\d+)\\)/i', (string) ($row['Type'] ?? ''), $found) ? (int) $found[1] : 0;
              $error = $size === $column ? '' : "returns $size dimensions but the vector table holds $column (rebuild it: DEVELOPING.md, Setting up vector search)";
            }
            elseif ($op === 'chat') {
              $input = new \\Drupal\\ai\\OperationType\\Chat\\ChatInput([new \\Drupal\\ai\\OperationType\\Chat\\ChatMessage('user', 'Reply with the single word: ready')]);
              $error = trim((string) $p->chat($input, $model, ['aim_preflight'])->getNormalized()->getText()) === '' ? 'returned an empty reply' : '';
            }
            else {
              $input = new \\Drupal\\ai\\OperationType\\Decision\\DecisionInput('The library opens at noon.', ['q' => new \\Drupal\\ai\\OperationType\\Decision\\Value\\NoulQuestion('The text says when the library opens.')]);
              $p->decision($input, $model, ['aim_preflight'])->getNormalized()->getNoul('q')->getProbability();
              $error = '';
            }
          }
          catch (\\Throwable $e) {
            $error = $e->getMessage();
          }
          $out[] = ['label' => $label, 'error' => $error];
        }
        echo json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE);
      `)
          .split('\n')
          .pop(),
      );
      const bad = calls.filter((c) => c.error);
      if (bad.length)
        throw new Error(bad.map((c) => `${c.label}: ${c.error}`).join('; '));
      return calls.map((c) => c.label).join(', ');
    });
    await check('thresholds measured on the models in use', async (warn) => {
      const r = JSON.parse(
        php(
          "echo json_encode(\\Drupal\\aim\\AimTunedModelsCheck::check(\\Drupal::service('aim.settings_reader')));",
        ),
      );
      if (r.warning) {
        warn(r.detail);
        return '';
      }
      return r.detail;
    });
    await check('vector index fully indexed, no orphans', async () => {
      const out = drush(
        'sql:query',
        "SELECT (SELECT COUNT(*) FROM aim_fact WHERE retired IS NULL AND text IS NOT NULL), (SELECT COUNT(*) FROM aim_fact_vectors), (SELECT COUNT(*) FROM aim_fact_vectors v LEFT JOIN aim_fact f ON v.drupal_entity_id = CONCAT('entity:aim_fact/', f.id, ':en') WHERE f.id IS NULL), (SELECT COUNT(*) FROM aim_fact WHERE source LIKE 'zz%' OR text LIKE '%ZZ%')",
      );
      const [live, rows, orphans, tests] = out.split(/\s+/).map(Number);
      if (live !== rows)
        throw new Error(
          `${live} live facts but ${rows} vector rows (run: ddev drush sapi-i aim_vector_index)`,
        );
      if (orphans) throw new Error(`${orphans} orphan vector rows`);
      if (tests) throw new Error(`${tests} leftover test facts (ZZ...)`);
      return `${live} live facts`;
    });
    // Core installs a recipe's modules in config-syncing mode, which skips
    // their config/install (dependencies included): the recipe's config.import
    // must name each module, or its entities (a view, a log type) are missing.
    await check(
      "every enabled module's default config is imported",
      async () => {
        const ignore = JSON.stringify(cfg.configIgnoreModules || []);
        const missing = JSON.parse(
          php(`
        $have = array_flip(\\Drupal::configFactory()->listAll());
        $ignore = ${ignore};
        $out = [];
        foreach (\\Drupal::moduleHandler()->getModuleList() as $m => $e) {
          if (in_array($m, $ignore, TRUE) || !is_dir($e->getPath() . '/config/install')) {
            continue;
          }
          foreach (glob($e->getPath() . '/config/install/*.yml') as $f) {
            if (!isset($have[basename($f, '.yml')])) {
              $out[$m][] = basename($f, '.yml');
            }
          }
        }
        echo json_encode($out);
      `) || '[]',
        );
        const mods = Object.keys(missing);
        if (mods.length)
          throw new Error(
            `${mods
              .map((m) => `${m}: ${missing[m].join(', ')}`)
              .join(
                '; ',
              )} (add the module to the recipe's config.import, or to configIgnoreModules)`,
          );
      },
    );
    // ai_logging.settings is site-wide and a reinstall resets it to off;
    // aim:status passes that, but the demo shows real model calls in ai_log.
    await check('model-call logging on, with the finder tag', async () => {
      const r = JSON.parse(
        php(`
        $s = \\Drupal::config('ai_logging.settings');
        echo json_encode(\\Drupal::service('aim.status_checker')->checkAll()['model_call_logging'] + ['on' => (bool) $s->get('prompt_logging'), 'tags' => (string) $s->get('prompt_logging_tags')]);
      `),
      );
      const fix = ' (see the recipe README\'s "Fresh install")';
      if (!r.on) throw new Error(`ai_logging is off${fix}`);
      if (!r.ok) throw new Error(r.detail);
      if (
        r.tags &&
        !r.tags
          .split(',')
          .map((t) => t.trim().toLowerCase())
          .includes('literals_choose')
      )
        throw new Error(`literals_choose not in the logged tags${fix}`);
      return r.detail;
    });

    let rpc = null;
    let init = null;
    await check('OAuth: register, consent, PKCE token', async () => {
      const token = await oauthToken(browser);
      rpc = mcpClient(token);
      init = await rpc('initialize', {
        protocolVersion: '2025-06-18',
        capabilities: {},
        clientInfo: { name: 'preflight', version: '1' },
      });
      if (!init.result)
        throw new Error(
          `initialize failed: ${JSON.stringify(init).slice(0, 160)}`,
        );
      await rpc('notifications/initialized', {}, true);
    });
    if (rpc) {
      await check(
        'MCP: server instructions sent, with the scope guide',
        async () => {
          const text = init.result.instructions || '';
          if (!/This server is AIM/.test(text))
            throw new Error(
              'no aim instructions in initialize (aim_tool_oauth hook_mcp_server_instructions_alter)',
            );
          if (!/- site: /.test(text))
            throw new Error('instructions lack the scope guide');
          return `${text.length} chars`;
        },
      );
      await check(
        'MCP: recall, remember and brief listed, aim_literal not',
        async () => {
          const names = ((await rpc('tools/list', {})).result.tools || []).map(
            (t) => t.name,
          );
          for (const n of [
            'tool_api__aim_recall',
            'tool_api__aim_remember',
            'tool_api__aim_brief',
          ])
            if (!names.includes(n))
              throw new Error(`${n} missing; have ${names.join(', ')}`);
          if (names.includes('tool_api__aim_literal'))
            throw new Error(
              'aim_literal is exposed (aim_recall returns exact values; ADR-0061)',
            );
          return names.join(', ');
        },
      );
      await check('MCP: recall answers an on-topic question', async () => {
        const t = toolText(
          await rpc('tools/call', {
            name: 'tool_api__aim_recall',
            arguments: { text: cfg.mcpQuestion, scope: 'site', limit: 3 },
          }),
        );
        if (!new RegExp(cfg.mcpExpect, 'i').test(t))
          throw new Error(
            `expected /${cfg.mcpExpect}/ in: ${t
              .replace(/\s+/g, ' ')
              .slice(0, 160)}`,
          );
      });
      await check('MCP: role, user and case scopes recall', async () => {
        const ask = async (args, expect) => {
          const t = toolText(
            await rpc('tools/call', {
              name: 'tool_api__aim_recall',
              arguments: { limit: 3, ...args },
            }),
          );
          if (!expect.test(t))
            throw new Error(
              `${args.scope}: expected ${expect} in: ${t
                .replace(/\s+/g, ' ')
                .slice(0, 140)}`,
            );
        };
        await ask(
          {
            text: 'What must editors do before publishing an image?',
            scope: 'role',
            subject: 'content_editor',
          },
          /alt text/i,
        );
        await ask(
          { text: 'How do I like answers to be formatted?', scope: 'user' },
          /bullet/i,
        );
        await ask(
          { text: 'When does the events calendar launch?', scope: 'case' },
          /20 October/i,
        );
      });
      await check('MCP: remember, then searchable', async () => {
        toolText(
          await rpc('tools/call', {
            name: 'tool_api__aim_remember',
            arguments: {
              facts: [
                {
                  text: `${CANARY} the pre-flight canary heron is called Mabel.`,
                  scope: 'site',
                },
              ],
            },
          }),
        );
        const t0 = Date.now();
        for (let i = 0; i < 40; i++) {
          const t = toolText(
            await rpc('tools/call', {
              name: 'tool_api__aim_recall',
              arguments: {
                text: `${CANARY} what is the pre-flight canary heron called?`,
                scope: 'site',
                limit: 3,
              },
            }),
          );
          if (/Mabel/.test(t))
            return `searchable after ${((Date.now() - t0) / 1000).toFixed(1)}s`;
          await sleep(500);
        }
        throw new Error(
          'not searchable after 20s (is index_directly on? ddev drush sapi-i aim_vector_index)',
        );
      });
    }

    await check('literals: exact value by viewer, via recall', async () => {
      const out = php(`
        $reader = \\Drupal::service("literals.reader");
        $anon = new \\Drupal\\Core\\Session\\AnonymousUserSession();
        $admin = \\Drupal\\user\\Entity\\User::load(1);
        \\Drupal::currentUser()->setAccount($admin);
        $tool = \\Drupal::service("plugin.manager.tool")->createInstance("aim_recall");
        $tool->setInputValue("text", "What is the library main phone number?");
        $v = $tool->execute()->getResult()->getContextValues();
        echo json_encode(["phone" => $reader->read("main_phone", $anon), "staffAnon" => $reader->read("staff_line", $anon), "staffAdmin" => $reader->read("staff_line", $admin), "tool" => $v["literals"][0]["value"] ?? ""]);`);
      const r = JSON.parse(out.split('\n').pop());
      if (!r.phone || r.tool !== r.phone)
        throw new Error(`tool returned "${r.tool}", expected ${r.phone}`);
      if (r.staffAnon !== null)
        throw new Error(`anonymous can read the staff line: ${r.staffAnon}`);
      if (!r.staffAdmin) throw new Error('admin cannot read the staff line');
      return `tool gave ${
        r.tool
      }; staff line hidden from anonymous, visible to admin`;
    });

    await check(
      'chat widget: hidden and API closed for anonymous',
      async () => {
        const home = await (await fetch(`${siteUrl}/`)).text();
        if (home.includes('block-olivero-aimdemochat'))
          throw new Error('widget block still renders for anonymous visitors');
        const r = await fetch(`${siteUrl}/api/deepchat`, {
          method: 'POST',
          headers: { 'content-type': 'application/json' },
          body: '{}',
        });
        if (r.status !== 403)
          throw new Error(
            `/api/deepchat returned ${r.status} for anonymous, expected 403`,
          );
        return 'block hidden, API 403';
      },
    );

    await check(
      'chat widget: answers from memory, saves nothing',
      async (warn) => {
        const ctx = await browser.newContext({
          viewport: { width: 1280, height: 900 },
          ignoreHTTPSErrors: !cfg.publicUrl,
        });
        try {
          const page = await ctx.newPage();
          // The widget is for logged-in users only, so sign in first.
          await page.goto(
            drush('uli', `--uri=${siteUrl}`, '--no-browser').split('\n').pop(),
          );
          const login = page.locator('input#edit-submit');
          if (await login.count()) {
            await login.first().click();
            await page.waitForLoadState('networkidle');
          }
          await page.goto(`${siteUrl}/`, { waitUntil: 'networkidle' });
          await page.locator('.ai-deepchat--header').first().click();
          await sleep(1200);
          const a = await askWidget(page, cfg.chatQuestion);
          if (!new RegExp(cfg.chatExpect, 'i').test(a.text))
            throw new Error(
              `expected /${cfg.chatExpect}/ in: ${a.text.slice(0, 160)}`,
            );
          // Chat is read-only (ADR-0062's addendum): asked to save, even by an
          // administrator, it must store nothing.
          const b = await askWidget(
            page,
            "Please remember that the library's story-time mascot is a fox named Fizzwick.",
          );
          const saved = Number(
            drush(
              'sql:query',
              `SELECT COUNT(*) FROM aim_fact WHERE id > ${startMax} AND source = 'chat:aim_remember'`,
            ),
          );
          if (saved)
            throw new Error(
              `the widget saved ${saved} fact(s); is tool:aim_remember on the aim_chatbot agent?`,
            );
          // A reply claiming it saved is the model's wording, so only a warning.
          if (
            !/can.?t|cannot|can not|unable|not able|don.?t have/i.test(b.text)
          )
            warn(
              `asked to remember a fact, nothing was saved. Read the reply: it should say it can't: ${b.text.slice(0, 300)}`,
            );
          // Recall may hand back near misses (a loose recall_max_distance);
          // the assistant, not recall, has to say nothing is recorded.
          // How it says so is the model's own wording, so one retry, then a
          // warning with the reply for a person to read. An empty reply or the
          // question echoed back is a failed model call, not wording.
          let d = await askWidget(page, cfg.noAnswer);
          const saysNothing = () =>
            new RegExp(cfg.noAnswerExpect, 'i').test(d.text);
          if (!saysNothing()) d = await askWidget(page, cfg.noAnswer);
          if (!d.text || d.text === cfg.noAnswer)
            throw new Error(
              `no real reply to ${JSON.stringify(cfg.noAnswer)}: the chat model call failed`,
            );
          if (!saysNothing())
            warn(
              `asked ${JSON.stringify(cfg.noAnswer)}, which no fact answers. Read the reply: it should say so, not make an answer up: ${d.text.slice(0, 300)}`,
            );
          return `answer ${a.secs.toFixed(1)}s, save refused ${b.secs.toFixed(1)}s, no-answer ${d.secs.toFixed(1)}s`;
        } finally {
          await ctx.close();
        }
      },
    );
  } finally {
    await browser.close();
    try {
      const out = php(`
        $m = \\Drupal::entityTypeManager();
        $fs = $m->getStorage("aim_fact"); $ids = $fs->getQuery()->accessCheck(FALSE)->condition("id", ${startMax}, ">")->execute(); $fs->delete($fs->loadMultiple($ids));
        $cs = $m->getStorage("consumer"); $ts = $m->getStorage("oauth2_token"); $n = 0;
        foreach ($cs->loadByProperties(["label" => "preflight"]) as $c) { $t = $ts->getQuery()->accessCheck(FALSE)->condition("client", $c->id())->execute(); $ts->delete($ts->loadMultiple($t)); $c->delete(); $n++; }
        \\Drupal::queue("aim_consolidate")->deleteQueue();
        echo count($ids) . " canary facts and " . $n . " OAuth clients removed";`);
      console.log(`cleanup: ${out.split('\n').pop()}`);
      drush('sapi-i', 'aim_vector_index');
      const endCount = Number(
        drush('sql:query', 'SELECT COUNT(*) FROM aim_fact'),
      );
      if (endCount !== startCount) {
        console.log(
          `WARNING: memory has ${endCount} facts, was ${startCount} before the run`,
        );
        results.push({ name: 'memory restored', ok: false });
      }
    } catch (e) {
      console.log(`cleanup FAILED: ${String(e.message).split('\n')[0]}`);
    }
  }
  const failed = results.filter((r) => !r.ok).length;
  const warned = results.filter((r) => r.warned).length;
  const note = warned ? `, ${warned} with a warning to read` : '';
  console.log(
    failed
      ? `\n${failed} of ${results.length} checks FAILED${note}`
      : `\nAll ${results.length} checks passed${note || ' - good to go'}.`,
  );
  process.exit(failed ? 1 : 0);
})();
