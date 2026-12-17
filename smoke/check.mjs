// Checks a freshly deployed site in Chromium. Exit code 1 means: roll back.
//
// SMOKE_CHECKS  JSON list of checks: [{"url": "...", "keyword": "...", "label": "..."}]
//               keyword and label are optional. Same fields as an Uptime Kuma
//               keyword monitor, so its checks can be reused here.
// SMOKE_URL     a single URL, checked for status and TYPO3 error pages only
// CHECKS_ENDPOINT  optional: without SMOKE_CHECKS, the list for the domain of
//               SMOKE_URL comes from <CHECKS_ENDPOINT>/<domain without www>.json.
//               The request carries the GitHub OIDC token of the run, so the job
//               needs the permission id-token: write. If the list cannot be
//               loaded, only SMOKE_URL is checked.
// AUTH_USER / AUTH_PASSWORD   optional basic auth (staging)
//
// A check passes when the page answers with 2xx, contains the keyword in its
// HTML and shows no TYPO3 or PHP error page. JavaScript errors in the browser
// are reported as warnings: they often come from third-party scripts and are
// no reason to take a release offline.

import { chromium } from 'playwright';

const ATTEMPTS = 3;
const PAUSE_MS = 15_000;
const ERROR_PAGE = /Oops, an error occurred|TYPO3 Exception|<b>Fatal error<\/b>/i;

async function loadRemoteChecks(endpoint, siteUrl) {
  const requestUrl = process.env.ACTIONS_ID_TOKEN_REQUEST_URL;
  const requestToken = process.env.ACTIONS_ID_TOKEN_REQUEST_TOKEN;
  if (!requestUrl || !requestToken) {
    console.log('::warning::Kein OIDC-Token (Berechtigung id-token: write fehlt), Prüfung nur mit SMOKE_URL');
    return '';
  }
  const domain = new URL(siteUrl).hostname.replace(/^www\./, '');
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
      console.log(`Keine Funktions-Checks für ${domain} in Kuma, Prüfung nur mit SMOKE_URL`);
      return '';
    }
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
    return await response.text();
  } catch (error) {
    console.log(`::warning::Liste der Checks nicht geladen (${listUrl}: ${error.message}), Prüfung nur mit SMOKE_URL`);
    return '';
  }
}

async function readChecks() {
  const checks = [];
  const single = (process.env.SMOKE_URL || '').trim();
  let raw = (process.env.SMOKE_CHECKS || '').trim();
  const endpoint = (process.env.CHECKS_ENDPOINT || '').trim();
  if (raw === '' && endpoint !== '' && single !== '') {
    raw = (await loadRemoteChecks(endpoint, single)).trim();
  }
  if (raw !== '') {
    let list;
    try {
      list = JSON.parse(raw);
    } catch (error) {
      console.log(`::error::SMOKE_CHECKS is not valid JSON: ${error.message}`);
      process.exit(1);
    }
    for (const item of Array.isArray(list) ? list : []) {
      if (item && typeof item.url === 'string' && item.url !== '') {
        checks.push({ url: item.url, keyword: item.keyword || '', label: item.label || '' });
      }
    }
  }
  if (single !== '' && !checks.some((check) => check.url === single)) {
    checks.unshift({ url: single, keyword: '', label: 'Startseite' });
  }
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
  console.log('Keine Prüfung eingerichtet (SMOKE_CHECKS, SMOKE_URL).');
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
