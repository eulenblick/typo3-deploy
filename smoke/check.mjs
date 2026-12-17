// Checks a freshly deployed site in Chromium. Exit code 1 means: roll back.
//
// SMOKE_CHECKS  JSON list of checks: [{"url": "...", "keyword": "...", "label": "..."}]
//               keyword and label are optional. Same fields as an Uptime Kuma
//               keyword monitor, so its checks can be reused here.
// SMOKE_SITES_FILE  file with one URL per line: the sites of the live release
//               that answered before the deploy (task typo3:collect_sites)
// SMOKE_URL     a further URL; "aus" switches the check off
// CHECKS_ENDPOINT  optional: without SMOKE_CHECKS, the checks for each domain
//               come from <CHECKS_ENDPOINT>/<domain without www>.json. The
//               request carries the GitHub OIDC token of the run, so the job
//               needs the permission id-token: write. If a list cannot be
//               loaded, only the start pages are checked.
// Each start page is checked for status and TYPO3 error pages.
// AUTH_USER / AUTH_PASSWORD   optional basic auth (staging)
//
// A check passes when the page answers with 2xx, contains the keyword in its
// HTML and shows no TYPO3 or PHP error page. JavaScript errors in the browser
// are reported as warnings: they often come from third-party scripts and are
// no reason to take a release offline.

import { existsSync, readFileSync } from 'node:fs';
import { chromium } from 'playwright';

const ATTEMPTS = 3;
const PAUSE_MS = 15_000;
const ERROR_PAGE = /Oops, an error occurred|TYPO3 Exception|<b>Fatal error<\/b>/i;

async function loadRemoteChecks(endpoint, domain) {
  const requestUrl = process.env.ACTIONS_ID_TOKEN_REQUEST_URL;
  const requestToken = process.env.ACTIONS_ID_TOKEN_REQUEST_TOKEN;
  if (!requestUrl || !requestToken) {
    console.log('::warning::Kein OIDC-Token (Berechtigung id-token: write fehlt), Checks aus Kuma entfallen');
    return [];
  }
  const listUrl = `${endpoint.replace(/\/+$/, '')}/${encodeURIComponent(domain)}.json`;
  try {
    const tokenUrl = new URL(requestUrl);
    tokenUrl.searchParams.set('audience', new URL(endpoint).origin);
    const tokenResponse = await fetch(tokenUrl, {
      headers: { Authorization: `Bearer ${requestToken}` },
      signal: AbortSignal.timeout(20_000),
    });
    if (!tokenResponse.ok) throw new Error(`OIDC-Token: HTTP ${tokenResponse.status}`);
    const { value } = await tokenResponse.json();
    const response = await fetch(listUrl, {
      headers: { Authorization: `Bearer ${value}` },
      signal: AbortSignal.timeout(20_000),
    });
    if (response.status === 404) {
      console.log(`Keine Funktions-Checks für ${domain} in Kuma`);
      return [];
    }
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
    return parseList(await response.text(), listUrl);
  } catch (error) {
    console.log(`::warning::Checks aus Kuma nicht geladen (${listUrl}: ${error.message}), geprüft werden nur die Startseiten`);
    return [];
  }
}

function parseList(raw, source) {
  let list;
  try {
    list = JSON.parse(raw);
  } catch (error) {
    console.log(`::error::${source} is not valid JSON: ${error.message}`);
    process.exit(1);
  }
  return (Array.isArray(list) ? list : [])
    .filter((item) => item && typeof item.url === 'string' && item.url !== '')
    .map((item) => ({ url: item.url, keyword: item.keyword || '', label: item.label || '' }));
}

function domainOf(url) {
  return new URL(url).hostname.replace(/^www\./, '');
}

async function readChecks() {
  const single = (process.env.SMOKE_URL || '').trim();
  if (single.toLowerCase() === 'aus') {
    console.log('Prüfung abgeschaltet (SMOKE_URL=aus).');
    process.exit(0);
  }
  // Start pages: the live sites from the server (SMOKE_SITES_FILE) and SMOKE_URL.
  const pages = [];
  const sitesFile = (process.env.SMOKE_SITES_FILE || '').trim();
  if (sitesFile !== '' && existsSync(sitesFile)) {
    pages.push(...readFileSync(sitesFile, 'utf8').split('\n').map((line) => line.trim()).filter(Boolean));
  }
  if (single !== '') pages.push(single);

  const checks = [];
  const add = (check) => {
    if (!checks.some((known) => known.url === check.url && known.keyword === check.keyword)) checks.push(check);
  };
  for (const url of pages) add({ url, keyword: '', label: `Startseite ${new URL(url).hostname}` });

  // Keyword monitors from Uptime Kuma, then the project's own checks from SMOKE_CHECKS on top.
  const endpoint = (process.env.CHECKS_ENDPOINT || '').trim();
  if (endpoint !== '') {
    for (const domain of [...new Set(pages.map(domainOf))]) {
      (await loadRemoteChecks(endpoint, domain)).forEach(add);
    }
  }
  const raw = (process.env.SMOKE_CHECKS || '').trim();
  if (raw !== '') parseList(raw, 'SMOKE_CHECKS').forEach(add);
  return checks;
}

async function runOnce(context, check) {
  const page = await context.newPage();
  const jsErrors = [];
  page.on('pageerror', (error) => jsErrors.push(error.message.split('\n')[0]));
  try {
    const response = await page.goto(check.url, { waitUntil: 'load', timeout: 30_000 });
    const status = response ? response.status() : 0;
    const html = response ? await response.text() : '';
    if (status < 200 || status > 299) {
      return { ok: false, reason: `HTTP ${status}`, jsErrors };
    }
    if (ERROR_PAGE.test(html)) {
      return { ok: false, reason: 'TYPO3- oder PHP-Fehlerseite', jsErrors };
    }
    if (check.keyword !== '' && !html.includes(check.keyword)) {
      return { ok: false, reason: `Begriff „${check.keyword}“ fehlt`, jsErrors };
    }
    return { ok: true, reason: `HTTP ${status}`, jsErrors };
  } catch (error) {
    return { ok: false, reason: error.message.split('\n')[0], jsErrors };
  } finally {
    await page.close();
  }
}

const checks = await readChecks();
if (checks.length === 0) {
  console.log('Nichts zu prüfen (keine erreichbare Site, kein SMOKE_URL).');
  process.exit(0);
}

const contextOptions = { ignoreHTTPSErrors: false };
if (process.env.AUTH_USER) {
  contextOptions.httpCredentials = {
    username: process.env.AUTH_USER,
    password: process.env.AUTH_PASSWORD || '',
  };
}

const browser = await chromium.launch();
const context = await browser.newContext(contextOptions);
let failed = 0;

for (const check of checks) {
  const name = check.label ? `${check.label} (${check.url})` : check.url;
  let result;
  for (let attempt = 1; attempt <= ATTEMPTS; attempt++) {
    result = await runOnce(context, check);
    if (result.ok) break;
    console.log(`${name}: Versuch ${attempt} fehlgeschlagen, ${result.reason}`);
    if (attempt < ATTEMPTS) await new Promise((resolve) => setTimeout(resolve, PAUSE_MS));
  }
  if (result.ok) {
    console.log(`ok   ${name}: ${result.reason}`);
  } else {
    failed++;
    console.log(`::error::Prüfung fehlgeschlagen: ${name}: ${result.reason}`);
  }
  for (const message of [...new Set(result.jsErrors)]) {
    console.log(`::warning::JavaScript-Fehler auf ${check.url}: ${message}`);
  }
}

await browser.close();
process.exit(failed > 0 ? 1 : 0);
