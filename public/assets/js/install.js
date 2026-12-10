// App installieren (PWA): fängt „beforeinstallprompt“ ab, erkennt iOS und den App-Modus.
// DOM-frei bis auf die übergebenen Objekte; alles injizierbar für Tests. Vertrag: docs/SCHNITTSTELLEN.md („install.js“).
import { safeStorage } from './settings.js';

export const INSTALL_HINT_KEY = 'rps.installHint'; // '1' = Karte auf der Startseite weggeklickt

/** iPhone/iPad (auch iPadOS, das sich als Mac ausgibt): Installation nur über „Teilen → Zum Home-Bildschirm“. */
export function isIosDevice(nav = globalThis.navigator) {
  if (!nav) return false;
  const ua = String(nav.userAgent ?? '');
  if (/iPad|iPhone|iPod/.test(ua)) return true;
  return /Macintosh/.test(ua) && Number(nav.maxTouchPoints) > 1;
}

/**
 * @param {{ win?, nav?, storage? }} o
 * @returns {{ mode():'installed'|'prompt'|'ios'|'unavailable', prompt():Promise<string>,
 *   shouldOfferCard():boolean, dismissCard():void, subscribe(fn):()=>void, dispose():void }}
 */
export function createInstaller({ win = globalThis, nav = globalThis.navigator, storage = safeStorage() } = {}) {
  let deferred = null;     // BeforeInstallPromptEvent, solange der Browser die Installation anbietet
  let installed = false;   // während dieser Sitzung installiert (appinstalled)
  const listeners = new Set();
  const emit = () => { for (const fn of listeners) fn(); };
  const standaloneQuery = win?.matchMedia?.('(display-mode: standalone)') ?? null;

  const isStandalone = () => standaloneQuery?.matches === true || nav?.standalone === true;

  const onPrompt = (e) => {
    e.preventDefault(); // kein Mini-Infobar, wir zeigen eigenen Button
    deferred = e;
    emit();
  };
  const onInstalled = () => {
    deferred = null;
    installed = true;
    emit();
  };
  win?.addEventListener?.('beforeinstallprompt', onPrompt);
  win?.addEventListener?.('appinstalled', onInstalled);
  standaloneQuery?.addEventListener?.('change', emit);

  const installer = {
    mode() {
      if (installed || isStandalone()) return 'installed';
      if (deferred) return 'prompt';
      if (isIosDevice(nav)) return 'ios';
      return 'unavailable';
    },
    /**
     * Installationsdialog des Browsers zeigen – nur aus einem Klick heraus aufrufen.
     * @returns {Promise<'accepted'|'dismissed'|'unavailable'>}
     */
    async prompt() {
      const e = deferred;
      if (!e) return 'unavailable';
      deferred = null; // ein Event kann nur einmal prompt() – danach bietet der Browser ggf. ein neues an
      emit();
      try {
        await e.prompt();
        const choice = await e.userChoice;
        return choice?.outcome === 'accepted' ? 'accepted' : 'dismissed';
      } catch {
        return 'unavailable';
      }
    },
    /** Karte „App installieren“ auf der Startseite: nur wenn möglich und nicht weggeklickt. */
    shouldOfferCard() {
      const m = installer.mode();
      return (m === 'prompt' || m === 'ios') && storage.getItem(INSTALL_HINT_KEY) !== '1';
    },
    dismissCard() {
      storage.setItem(INSTALL_HINT_KEY, '1');
      emit();
    },
    subscribe(fn) {
      listeners.add(fn);
      return () => listeners.delete(fn);
    },
    dispose() {
      win?.removeEventListener?.('beforeinstallprompt', onPrompt);
      win?.removeEventListener?.('appinstalled', onInstalled);
      standaloneQuery?.removeEventListener?.('change', emit);
      listeners.clear();
    },
  };
  return installer;
}

/**
 * Service Worker (public/sw.js) registrieren: ohne Cache, nur für Benachrichtigungs-Klicks. Fehler sind still.
 * onOpen(hash): der SW meldet einen Klick auf eine Benachrichtigung, die App soll zu `hash` springen.
 */
export function registerServiceWorker({ nav = globalThis.navigator, origin = globalThis.location?.origin, onOpen = () => {} } = {}) {
  const sw = nav?.serviceWorker;
  if (!sw?.register) return Promise.resolve(null);
  sw.addEventListener?.('message', (e) => {
    const hash = openHash(e.data, origin);
    if (hash !== null) onOpen(hash);
  });
  sw.startMessages?.(); // Nachrichten auch vor dem Laden fertig zustellen
  return sw.register('sw.js', { scope: './' }).catch(() => null);
}

/** Nachricht { type: 'rps.open', url } → Hash ('#k7f3qa', '' = Startseite) oder null (fremd/ungültig). */
export function openHash(data, origin) {
  if (data?.type !== 'rps.open' || typeof data.url !== 'string') return null;
  try {
    const url = new URL(data.url);
    return url.origin === origin ? url.hash : null;
  } catch {
    return null;
  }
}
