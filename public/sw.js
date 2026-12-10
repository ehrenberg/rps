// Service Worker – bewusst ohne fetch-Handler und ohne Cache: kein Offline-Modus, keine veralteten Assets.
// Aufgaben: Klick auf eine System-Benachrichtigung (registration.showNotification aus notify.js) öffnet die App.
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
