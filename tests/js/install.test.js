import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createInstaller, isIosDevice, openHash, registerServiceWorker, INSTALL_HINT_KEY } from '../../public/assets/js/install.js';
import { memoryStorage } from './helpers.js';

/** Fake-window mit Event-Listenern und steuerbarem display-mode. */
function fakeWin({ standalone = false } = {}) {
  const handlers = new Map();
  const query = { matches: standalone, addEventListener() {}, removeEventListener() {} };
  return {
    query,
    addEventListener: (t, fn) => handlers.set(t, fn),
    removeEventListener: (t) => handlers.delete(t),
    matchMedia: () => query,
    fire: (t, e = {}) => handlers.get(t)?.(e),
    has: (t) => handlers.has(t),
  };
}
const ANDROID = { userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) Chrome/131.0 Mobile', maxTouchPoints: 5 };
const IPHONE = { userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Version/18.1 Mobile/15E148 Safari/604.1', maxTouchPoints: 5 };
const IPAD_DESKTOP = { userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.1 Safari/605.1.15', maxTouchPoints: 5 };
const MAC = { userAgent: IPAD_DESKTOP.userAgent, maxTouchPoints: 0 };

function fakePromptEvent(outcome = 'accepted') {
  return {
    prevented: false, prompted: 0,
    preventDefault() { this.prevented = true; },
    async prompt() { this.prompted += 1; },
    userChoice: Promise.resolve({ outcome }),
  };
}

test('isIosDevice: iPhone und iPadOS (Mac-UA mit Touch), nicht Mac/Android', () => {
  assert.equal(isIosDevice(IPHONE), true);
  assert.equal(isIosDevice(IPAD_DESKTOP), true);
  assert.equal(isIosDevice(MAC), false);
  assert.equal(isIosDevice(ANDROID), false);
  assert.equal(isIosDevice(undefined), false);
});

test('Installer: ohne Angebot nicht verfügbar, nach beforeinstallprompt installierbar', async () => {
  const win = fakeWin();
  const inst = createInstaller({ win, nav: ANDROID, storage: memoryStorage() });
  assert.equal(inst.mode(), 'unavailable');
  assert.equal(inst.shouldOfferCard(), false);
  assert.equal(await inst.prompt(), 'unavailable');

  let calls = 0;
  inst.subscribe(() => { calls += 1; });
  const e = fakePromptEvent('accepted');
  win.fire('beforeinstallprompt', e);
  assert.equal(e.prevented, true, 'Mini-Infobar unterdrückt');
  assert.equal(inst.mode(), 'prompt');
  assert.equal(inst.shouldOfferCard(), true);
  assert.equal(calls, 1);

  assert.equal(await inst.prompt(), 'accepted');
  assert.equal(e.prompted, 1);
  assert.equal(inst.mode(), 'unavailable', 'Event ist verbraucht');
  win.fire('appinstalled');
  assert.equal(inst.mode(), 'installed');
  assert.equal(inst.shouldOfferCard(), false);
});

test('Installer: abgelehnt → dismissed; Fehler beim prompt → unavailable', async () => {
  const win = fakeWin();
  const inst = createInstaller({ win, nav: ANDROID, storage: memoryStorage() });
  win.fire('beforeinstallprompt', fakePromptEvent('dismissed'));
  assert.equal(await inst.prompt(), 'dismissed');
  const broken = fakePromptEvent();
  broken.prompt = async () => { throw new Error('schon benutzt'); };
  win.fire('beforeinstallprompt', broken);
  assert.equal(await inst.prompt(), 'unavailable');
});

test('Installer: iOS zeigt Anleitung, im App-Modus nichts', () => {
  const ios = createInstaller({ win: fakeWin(), nav: IPHONE, storage: memoryStorage() });
  assert.equal(ios.mode(), 'ios');
  assert.equal(ios.shouldOfferCard(), true);
  const homeScreen = createInstaller({ win: fakeWin(), nav: { ...IPHONE, standalone: true }, storage: memoryStorage() });
  assert.equal(homeScreen.mode(), 'installed');
  const pwa = createInstaller({ win: fakeWin({ standalone: true }), nav: ANDROID, storage: memoryStorage() });
  assert.equal(pwa.mode(), 'installed');
});

test('Installer: Karte lässt sich dauerhaft ausblenden', () => {
  const storage = memoryStorage();
  const inst = createInstaller({ win: fakeWin(), nav: IPHONE, storage });
  let calls = 0;
  inst.subscribe(() => { calls += 1; });
  inst.dismissCard();
  assert.equal(storage.getItem(INSTALL_HINT_KEY), '1');
  assert.equal(inst.shouldOfferCard(), false);
  assert.equal(inst.mode(), 'ios', 'Einstellungen bieten es weiter an');
  assert.equal(calls, 1);
  assert.equal(createInstaller({ win: fakeWin(), nav: IPHONE, storage }).shouldOfferCard(), false);
});

test('Installer: dispose entfernt Listener; ohne window kein Fehler', () => {
  const win = fakeWin();
  const inst = createInstaller({ win, nav: ANDROID, storage: memoryStorage() });
  assert.equal(win.has('beforeinstallprompt'), true);
  inst.dispose();
  assert.equal(win.has('beforeinstallprompt'), false);
  assert.equal(createInstaller({ win: undefined, nav: undefined, storage: memoryStorage() }).mode(), 'unavailable');
});

test('openHash: nur rps.open von gleicher Herkunft', () => {
  const o = 'https://rps.bastianswelt.de';
  assert.equal(openHash({ type: 'rps.open', url: `${o}/#k7f3qa` }, o), '#k7f3qa');
  assert.equal(openHash({ type: 'rps.open', url: `${o}/` }, o), '');
  assert.equal(openHash({ type: 'rps.open', url: 'https://evil.example/#k7f3qa' }, o), null);
  assert.equal(openHash({ type: 'other', url: `${o}/#x` }, o), null);
  assert.equal(openHash({ type: 'rps.open', url: 'kein url' }, o), null);
  assert.equal(openHash(null, o), null);
});

test('registerServiceWorker: registriert sw.js im App-Scope, leitet Klick-Nachrichten weiter', async () => {
  const o = 'https://rps.bastianswelt.de';
  let onMessage = null;
  const calls = [];
  const nav = { serviceWorker: {
    addEventListener: (t, fn) => { if (t === 'message') onMessage = fn; },
    startMessages() {},
    register: async (...args) => { calls.push(args); return { scope: `${o}/` }; },
  } };
  const opened = [];
  const reg = await registerServiceWorker({ nav, origin: o, onOpen: (hash) => opened.push(hash) });
  assert.deepEqual(calls, [['sw.js', { scope: './' }]]);
  assert.deepEqual(reg, { scope: `${o}/` });
  onMessage({ data: { type: 'rps.open', url: `${o}/#k7f3qa` } });
  onMessage({ data: { type: 'rps.open', url: 'https://evil.example/#x' } });
  assert.deepEqual(opened, ['#k7f3qa']);

  assert.equal(await registerServiceWorker({ nav: {} }), null, 'ohne Service-Worker-Unterstützung still');
  const failing = { serviceWorker: { register: async () => { throw new Error('unsicherer Kontext'); } } };
  assert.equal(await registerServiceWorker({ nav: failing }), null);
});
