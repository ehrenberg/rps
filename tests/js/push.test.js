import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createPush, b64urlToBytes, subscriptionPayload } from '../../public/assets/js/push.js';

const SUB = { endpoint: 'https://fcm.googleapis.com/fcm/send/x', expirationTime: null, keys: { p256dh: 'BPk', auth: 'au' } };

/** Fake-Navigator mit Service Worker und PushManager. */
function fakeNav({ existing = null } = {}) {
  const calls = { subscribe: [], unsubscribed: 0 };
  let current = existing;
  const pushManager = {
    getSubscription: async () => current,
    subscribe: async (opts) => {
      calls.subscribe.push(opts);
      current = { toJSON: () => SUB, unsubscribe: async () => { calls.unsubscribed += 1; current = null; return true; } };
      return current;
    },
  };
  const reg = { pushManager };
  return { nav: { serviceWorker: { getRegistration: async () => reg, ready: Promise.resolve(reg) } }, calls };
}

function fakeApi() {
  const calls = [];
  const fn = async (action, params) => {
    calls.push([action, params]);
    if (action === 'vapid') return { key: 'BAEC' };
    return { ok: true };
  };
  return { fn, calls };
}

globalThis.PushManager ??= class {};

test('b64urlToBytes / subscriptionPayload', () => {
  assert.deepEqual([...b64urlToBytes('-_8')], [0xfb, 0xff]);
  assert.deepEqual(subscriptionPayload({ toJSON: () => SUB }), { endpoint: SUB.endpoint, keys: SUB.keys });
  assert.equal(subscriptionPayload({ endpoint: 'x' }), null);
  assert.equal(subscriptionPayload(null), null);
});

test('Push: ohne Erlaubnis nichts, mit Erlaubnis anmelden und je Raum melden', async () => {
  const { nav, calls } = fakeNav();
  const api = fakeApi();
  let wanted = false;
  const push = createPush({ nav, apiFn: api.fn, isWanted: () => wanted });
  assert.equal(await push.register([{ code: 'abc234', token: 't1' }]), false);
  assert.equal(api.calls.length, 0);
  wanted = true;
  assert.equal(await push.register([{ code: 'abc234', token: 't1' }, { code: 'xyz234', token: 't2' }]), true);
  assert.equal(calls.subscribe.length, 1);
  assert.equal(calls.subscribe[0].userVisibleOnly, true);
  assert.deepEqual([...calls.subscribe[0].applicationServerKey], [4, 1, 2]);
  assert.deepEqual(api.calls.map(([a, p]) => [a, p?.code, p?.sub?.endpoint]), [
    ['vapid', undefined, undefined],
    ['push', 'abc234', SUB.endpoint],
    ['push', 'xyz234', SUB.endpoint],
  ]);
  // zweites Mal: bestehende Anmeldung, kein neuer vapid-Abruf
  await push.register([{ code: 'abc234', token: 't1' }]);
  assert.equal(calls.subscribe.length, 1);
  assert.equal(api.calls.filter(([a]) => a === 'vapid').length, 1);
});

test('Push: abmelden beim Browser und Server', async () => {
  const { nav, calls } = fakeNav();
  const api = fakeApi();
  const push = createPush({ nav, apiFn: api.fn, isWanted: () => true });
  await push.register([{ code: 'abc234', token: 't1' }]);
  await push.unregister([{ code: 'abc234', token: 't1' }]);
  assert.equal(calls.unsubscribed, 1);
  assert.deepEqual(api.calls.at(-1), ['push', { code: 'abc234', token: 't1', sub: null }]);
});

test('Push: Fehler beim Anmelden sind still', async () => {
  const nav = { serviceWorker: { getRegistration: async () => ({ pushManager: { getSubscription: async () => null, subscribe: async () => { throw new Error('AbortError'); } } }) } };
  const push = createPush({ nav, apiFn: fakeApi().fn, isWanted: () => true });
  assert.equal(await push.register([{ code: 'abc234', token: 't1' }]), false);
  const none = createPush({ nav: {}, isWanted: () => true });
  assert.equal(none.supported, false);
  assert.equal(await none.register([{ code: 'abc234', token: 't1' }]), false);
});
