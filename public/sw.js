// Service Worker – bewusst ohne fetch-Handler und ohne Cache: kein Offline-Modus, keine veralteten Assets.
// Aufgaben: Web-Push empfangen und anzeigen (vom eigenen Server, verschlüsselt über den Push-Dienst des
// Browsers); Klick auf eine System-Benachrichtigung (Push oder notify.js) öffnet die App.
// Erwartet optional notification.data.url (relativ zum Scope, z. B. './#k7f3qa').
'use strict';

self.addEventListener('install', () => { self.skipWaiting(); });
self.addEventListener('activate', (event) => { event.waitUntil(self.clients.claim()); });

/** Ziel-URL aus der Benachrichtigung, nur gleiche Herkunft und innerhalb des Scopes; sonst Startseite. */
function targetUrl(data) {
  const scope = self.registration.scope;
  try {
    const url = new URL(typeof data?.url === 'string' ? data.url : './', scope);
    if (url.origin === self.location.origin && url.href.startsWith(scope)) return url.href;
  } catch { /* ungültige URL → Startseite */ }
  return scope;
}

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const url = targetUrl(event.notification.data);
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const client = windows.find((c) => c.url.startsWith(self.registration.scope)) ?? null;
    if (client) {
      // Hash-Routing: die offene App springt selbst (main.js hört auf 'rps.open'), kein Neuladen.
      client.postMessage({ type: 'rps.open', url });
      await client.focus().catch(() => {});
      return;
    }
    await self.clients.openWindow(url);
  })());
});

const ROOM_CODE_RE = /^[23456789abcdefghjkmnpqrstuvwxyz]{6}$/;
const text = (v, max, fallback) => (typeof v === 'string' && v !== '' ? v.slice(0, max) : fallback);

self.addEventListener('push', (event) => {
  let data = {};
  try { data = event.data?.json() ?? {}; } catch { /* leere/ungültige Nachricht → Standardtext */ }
  const code = typeof data.code === 'string' && ROOM_CODE_RE.test(data.code) ? data.code : null;
  event.waitUntil((async () => {
    // App ist offen und im Blick → sie zeigt es selbst, keine doppelte Meldung
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    if (windows.some((c) => c.visibilityState === 'visible' && c.focused)) return;
    await self.registration.showNotification(text(data.title, 80, 'Schere Stein Papier'), {
      body: text(data.body, 200, 'Es gibt Neuigkeiten in deinem Spiel.'),
      tag: code ? `rps-${code}` : 'rps',
      icon: 'assets/img/icon-192.png',
      lang: 'de',
      data: { url: code ? `./#${code}` : './' },
    });
  })());
});
