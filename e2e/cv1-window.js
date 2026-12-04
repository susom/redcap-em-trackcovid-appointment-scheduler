// RSSD-29293: which dates can a brand-new participant book for the Study Entry (CV1) visit?
//
//   docker exec redcap_2023_1_web php /var/www/html/modules-local/trackcovid_shared_scheduler_v9.9.9/e2e/fixtures/seed_cv1_window.php seed
//   node e2e/cv1-window.js [label]
//
// Opens the participant scheduler exactly as a participant does after the chart-login EM signs them in
// (that EM is not installed locally, so the script sets the same `login` cookie it would set:
// sha256(record_id)). Then it clicks "Schedule" on the CV1 row and reads the appointment list.
// Prints the window the page advertises, the first/last offered slot, and whether any 2027 slot is offered.
// Screenshots (desktop + phone) go to e2e/shots/.
const path = require('path');
const fs = require('fs');
const crypto = require('crypto');
const { chromium } = require(process.env.PLAYWRIGHT_PATH ||
  path.join(__dirname, '../../proj_mica_v9.9.9/node_modules/playwright'));

const BASE = process.env.SCHED_BASE || 'http://redcap.local';
const HOST_RULES = process.env.SCHED_HOST_RULES || 'MAP redcap.local 127.0.0.1';
const PID = process.env.SCHED_PID || '233';
const RECORD = process.env.SCHED_RECORD || 'E2E-CV1-001';
const CV1_LABEL = 'Study Entry';
const CV1_EVENT = process.env.SCHED_CV1_EVENT || '855';
const label = process.argv[2] || 'run';
const SHOTS = path.join(__dirname, 'shots');
fs.mkdirSync(SHOTS, { recursive: true });

const url = `${BASE}/api/?type=module&prefix=trackcovid_shared_scheduler&page=src%2Fuser&pid=${PID}&NOAUTH&id=${encodeURIComponent(RECORD)}`;

async function run(browser, viewport, tag) {
  const ctx = await browser.newContext({ viewport, isMobile: viewport.width < 600, hasTouch: viewport.width < 600 });
  await ctx.addCookies([{
    name: 'login', value: crypto.createHash('sha256').update(RECORD).digest('hex'),
    domain: 'redcap.local', path: '/',
  }]);
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));

  await page.goto(url, { waitUntil: 'networkidle' });
  const row = page.locator('tr', { hasText: CV1_LABEL }).first();
  await row.waitFor({ timeout: 20000 });
  const rowText = (await row.innerText()).replace(/\s+/g, ' ').trim();
  const advertised = (rowText.match(/Schedule between ([\d-]+) and ([\d-]+)/) || []).slice(1);
  await page.screenshot({ path: path.join(SHOTS, `${label}-${tag}-visits.png`), fullPage: true });
  // TAMPER=<slot id>: post a booking for that slot straight to book.php (bypasses the UI, like a crafted request).
  // Sets the CV1 reservation event and participant itself, so it also works when the row has no Schedule button.
  const tamperPost = () => page.evaluate(async ({ slotId, eventId, record }) => {
    const rec = Object.assign({}, User.record, {
      reservation_event_id: eventId, participant_id: record, redcap_csrf_token: jQuery('#redcap_csrf_token').val(),
      record_id: slotId, event_id: User.slotsEventId, usertimezone: User.userTimezone,
      calendarDate: '20270302', calendarStartTime: '1000', calendarEndTime: '1030',
    });
    const r = await fetch(User.submitURL, { method: 'POST', body: new URLSearchParams(rec), credentials: 'include' });
    return { slot: slotId, httpStatus: r.status, response: (await r.text()).slice(0, 200) };
  }, { slotId: process.env.TAMPER, eventId: CV1_EVENT, record: RECORD });

  if (await row.locator('.get-list').count() === 0) {          // booked, or booking closed
    const tamper = process.env.TAMPER && tag === 'desktop' ? await tamperPost() : null;
    await ctx.close();
    return { tag, schedulable: false, cv1Row: rowText, jsErrors: errors, ...(tamper ? { tamper } : {}) };
  }

  const [listResp] = await Promise.all([
    page.waitForResponse(r => r.url().includes('src%2Flist') || r.url().includes('src/list')),
    row.locator('.get-list').click(),
  ]);
  const body = await listResp.json().catch(() => ({ data: [] }));
  await page.locator('#generic-modal').waitFor({ state: 'visible', timeout: 10000 }).catch(() => {});
  await page.waitForTimeout(800);
  await page.screenshot({ path: path.join(SHOTS, `${label}-${tag}-slots.png`), fullPage: false });

  // list.php rows: [m/d/Y, location, time, book button, unix start]
  const dates = (body.data || []).map(r => {
    const m = String(r[0]).match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
    return m ? `${m[3]}-${m[1]}-${m[2]}` : null;
  }).filter(Boolean).sort();
  const modalText = await page.locator('#generic-modal').innerText().catch(() => '');

  const tamper = process.env.TAMPER && tag === 'desktop' ? await tamperPost() : null;

  // BOOK=1: book the first 2027 slot the way a participant does (click its "Book" button)
  let booking = null;
  if (process.env.BOOK === '1' && tag === 'desktop') {
    // pick the first 2027 day in the "Days Filter" dropdown, as a participant would (list pages 50 rows)
    const day = await page.locator('#day-options option').evaluateAll(
      os => (os.map(o => o.value).find(v => v.endsWith('/2027')) || ''));
    if (day) await page.selectOption('#day-options', day);
    const slotRow = page.locator('#list-result tbody tr', { hasText: '/2027' }).first();
    if (await slotRow.count()) {
      const when = (await slotRow.innerText()).replace(/\s+/g, ' ').trim();
      page.on('dialog', d => d.accept());
      const [resp] = await Promise.all([
        page.waitForResponse(r => /src(%2F|\/)book/.test(r.url())),
        slotRow.locator('.time-slot').click(),
      ]);
      const text = await resp.text();
      await page.waitForTimeout(1500);
      await page.screenshot({ path: path.join(SHOTS, `${label}-${tag}-booked.png`), fullPage: true });
      const cv1After = (await page.locator('tr', { hasText: CV1_LABEL }).first().innerText()).replace(/\s+/g, ' ').trim();
      booking = { slot: when, httpStatus: resp.status(), response: text.slice(0, 300), cv1RowAfter: cv1After };
    } else {
      booking = { error: 'no 2027 slot row in the list' };
    }
  }

  await ctx.close();
  return {
    tag, advertised, slotsOffered: dates.length,
    firstSlot: dates[0] || null, lastSlot: dates[dates.length - 1] || null,
    offers2027: dates.some(d => d.startsWith('2027')),
    modalShows2027: /\/2027/.test(modalText),
    slotsAfter0228: dates.filter(d => d > '2027-02-28').length,
    offers0228: dates.includes('2027-02-28'),
    jsErrors: errors,
    ...(booking ? { booking } : {}),
    ...(tamper ? { tamper } : {}),
  };
}

(async () => {
  const browser = await chromium.launch({ args: [`--host-resolver-rules=${HOST_RULES}`] });
  try {
    const results = [
      await run(browser, { width: 1366, height: 900 }, 'desktop'),
      await run(browser, { width: 390, height: 844 }, 'phone'),
    ];
    console.log(JSON.stringify({ label, today: new Date().toISOString().slice(0, 10), results }, null, 2));
  } finally {
    await browser.close();
  }
})().catch(e => { console.error(e); process.exit(1); });
