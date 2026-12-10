// Web-Push: Browser beim Push-Dienst anmelden und die Adresse je Raum an den Server geben.
// So kommen Meldungen auch an, wenn das Handy die Seite eingefroren hat oder der Browser zu ist.
// DOM-frei; Navigator und API injizierbar. Vertrag: docs/SCHNITTSTELLEN.md („push.js“).
import { api } from './net.js';

export const PUSH_READY_MS = 5000;

/** base64url → Uint8Array (applicationServerKey). */
export function b64urlToBytes(s) {
  const b64 = s.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - (s.length % 4)) % 4);
  const bin = atob(b64);
  return Uint8Array.from(bin, (c) => c.charCodeAt(0));
}

/** Nur was der Server braucht: { endpoint, keys: { p256dh, auth } } oder null. */
export function subscriptionPayload(sub) {
  const json = typeof sub?.toJSON === 'function' ? sub.toJSON() : sub;
  const { endpoint, keys } = json ?? {};
  if (typeof endpoint !== 'string' || typeof keys?.p256dh !== 'string' || typeof keys?.auth !== 'string') return null;
  return { endpoint, keys: { p256dh: keys.p256dh, auth: keys.auth } };
}

/**
 * @param {{ nav?, apiFn?, isWanted?:()=>boolean, timers? }} o
 *   isWanted: Benachrichtigungen eingeschaltet und erlaubt (notifier.isEnabled)
 */
export function createPush({ nav = globalThis.navigator, apiFn = api, isWanted = () => false, timers = globalThis } = {}) {
  const supported = Boolean(nav?.serviceWorker) && typeof globalThis.PushManager !== 'undefined';

  /** Registrierung des Service Workers (wartet kurz, falls er noch startet). */
  async function registration() {
    const sw = nav?.serviceWorker;
    if (!sw) return null;
    const existing = await sw.getRegistration?.().catch(() => null);
    if (existing?.pushManager) return existing;
    if (!sw.ready) return null;
    return Promise.race([sw.ready, new Promise((r) => timers.setTimeout(() => r(null), PUSH_READY_MS))]);
  }

  /** Bestehende Anmeldung oder neue (fragt nicht nach Erlaubnis – die muss schon erteilt sein). */
  async function subscription() {
    const reg = await registration();
    if (!reg?.pushManager) return null;
    let sub = await reg.pushManager.getSubscription();
    if (!sub) {
      const { key } = await apiFn('vapid');
      sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64urlToBytes(key) });
    }
    return subscriptionPayload(sub);
  }

  return {
    supported,
    /**
     * Adresse für diese Räume beim Server hinterlegen. Still bei jedem Fehler.
     * @param {{code:string, token:string}[]} rooms
     * @returns {Promise<boolean>} true, wenn angemeldet
     */
    async register(rooms) {
      if (!supported || !isWanted() || rooms.length === 0) return false;
      try {
        const sub = await subscription();
        if (!sub) return false;
        await Promise.allSettled(rooms.map(({ code, token }) => apiFn('push', { code, token, sub })));
        return true;
      } catch {
        return false;
      }
    },
    /** Abmelden: beim Push-Dienst und (best effort) für diese Räume beim Server. */
    async unregister(rooms) {
      if (!supported) return;
      try {
        const reg = await registration();
        const sub = await reg?.pushManager?.getSubscription();
        await sub?.unsubscribe();
      } catch { /* still */ }
      await Promise.allSettled(rooms.map(({ code, token }) => apiFn('push', { code, token, sub: null })));
    },
  };
}
