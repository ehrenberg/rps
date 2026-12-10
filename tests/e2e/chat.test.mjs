// E2E Turnier-Chat: Nachrichten und Reaktionen kommen an, kein HTML, Chat bleibt nach dem Start im Turnierbaum.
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

test('Turnier: Chat mit Emoji-Reaktionen in Lobby und Turnierbaum', async () => {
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
  // Wer ein Freilos hat, landet im Baum und chattet dort weiter; der Verlauf bleibt
  const inTree = await Promise.any(players.map(async (p) => { await p.page.waitForSelector('.screen--bracket', { timeout: TIMEOUT }); return p.page; }));
  assert.equal(await inTree.$$eval('.chat__msg', (l) => l.length), 2, 'Verlauf aus der Lobby bleibt');
  assert.match(await inTree.textContent('.bbyes'), /kampflos weiter/);
  await say(inTree, 'Viel Glück euch!');
  await shot(inTree, 'bracket-chat-375');

  for (const p of players) assert.deepEqual(p.problems, [], 'keine Konsolenfehler');
});
