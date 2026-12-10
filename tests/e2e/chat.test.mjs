// E2E Lobby-Chat im Turnier: Nachrichten und Reaktionen kommen an, kein HTML, Chat weg nach dem Start.
// Braucht den laufenden Server (npm run up). Basis-URL: RPS_BASE_URL. SHOTS_DIR: optional Screenshots.
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { MOBILE, DESKTOP, launchBrowser, newPlayer, createRoom, joinRoom } from './helpers.mjs';

let browser;
before(async () => { browser = await launchBrowser(); });
after(async () => { await browser?.close(); });

const TIMEOUT = 10_000;
const shot = (page, name) => process.env.SHOTS_DIR
  ? page.screenshot({ path: `${process.env.SHOTS_DIR}/${name}.png`, fullPage: true }) : null;

async function say(page, text) {
  await page.fill('.chat__input', text);
  await page.click('.chat__send');
  await page.waitForFunction(() => document.querySelector('.chat__input').value === '', null, { timeout: TIMEOUT });
}

test('Turnier-Lobby: Chat mit Emoji-Reaktionen, verschwindet beim Start', async () => {
  const players = [await newPlayer(browser, DESKTOP), await newPlayer(browser, MOBILE), await newPlayer(browser, MOBILE)];
  const [A, B, C] = players.map((p) => p.page);
  const code = await createRoom(A, 'tournament', 'Anna');
  await joinRoom(B, code, 'Ben');
  await joinRoom(C, code, 'Cem');
  await B.waitForSelector('.chat');
  assert.match(await B.textContent('.chat__empty'), /sag Hallo/);

  await say(B, 'Hallo zusammen 👋');
  await A.waitForSelector('.chat__msg', { timeout: TIMEOUT });
  assert.equal(await A.textContent('.chat__msg .chat__name'), 'Ben');
  assert.equal(await A.textContent('.chat__msg .chat__text'), 'Hallo zusammen 👋');
  assert.equal(await B.textContent('.chat__msg--me .chat__name'), 'du');

  // Nutzertext bleibt Text
  await say(A, '<img src=x onerror="window.pwned=1"><b>fett</b>');
  await C.waitForFunction(() => document.querySelectorAll('.chat__msg').length === 2, null, { timeout: TIMEOUT });
  assert.equal(await C.$('.chat__text img, .chat__text b'), null);
  assert.equal(await C.evaluate(() => window.pwned), undefined);

  // Reaktion aus der Lobby schwebt bei den anderen
  await C.click('.chat .reactions__btn');
  await A.waitForSelector('.fx-emoji', { state: 'attached', timeout: TIMEOUT });
  await shot(B, 'lobby-chat-375');
  await shot(A, 'lobby-chat-desktop');

  await A.click('.lobby__status .btn--primary');
  await B.waitForSelector('.screen--bracket, .arena', { timeout: TIMEOUT });
  assert.equal(await B.$('.chat'), null, 'nach dem Start kein Lobby-Chat mehr');

  for (const p of players) assert.deepEqual(p.problems, [], 'keine Konsolenfehler');
});
