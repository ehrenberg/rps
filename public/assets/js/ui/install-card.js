// „App installieren“: Karte auf der Startseite, Zeile in den Einstellungen, iOS-Anleitung.
import { h } from './dom.js';
import { icon } from './icons.js';
import { confirmDialog } from './components.js';
import { showToast } from './toast.js';

const IOS_TITLE = 'Zum Home-Bildschirm';

/** Anleitung für iPhone/iPad: dort gibt es keinen Installieren-Dialog, nur das Teilen-Menü. */
export function showIosHelp() {
  const step = (n, ...children) => h('li', { class: 'install-steps__step' },
    h('span', { class: 'install-steps__num', 'aria-hidden': 'true' }, String(n)), h('span', {}, ...children));
  return confirmDialog({
    title: IOS_TITLE,
    text: 'So kommt Schere Stein Papier als App auf dein iPhone oder iPad:',
    content: h('ol', { class: 'install-steps' },
      step(1, 'Tippe in Safari unten (iPad: oben) auf ', h('strong', {}, 'Teilen'), ' ', icon('share', { size: 18, className: 'icon icon--inline' }), '.'),
      step(2, 'Scrolle und wähle ', h('strong', {}, '„Zum Home-Bildschirm“'), ' ', icon('plusSquare', { size: 18, className: 'icon icon--inline' }), '.'),
      step(3, 'Tippe auf ', h('strong', {}, 'Hinzufügen'), ' – fertig. Die App startet dann ohne Browserleiste.')),
    confirmLabel: 'Alles klar',
    cancelLabel: null,
  });
}

/** Klick auf „Installieren“: Browser-Dialog (Android/Chrome/Edge) oder iOS-Anleitung. */
export async function startInstall(installer) {
  const mode = installer.mode();
  if (mode === 'ios') { await showIosHelp(); return; }
  if (mode !== 'prompt') return;
  const result = await installer.prompt();
  if (result === 'unavailable') showToast('Installieren geht gerade nicht – probier es über das Browsermenü.', { kind: 'error' });
}

/** Karte auf der Startseite, nur sichtbar wenn installierbar und nicht weggeklickt. */
export function installCard(installer) {
  const wrap = h('div', { class: 'install-card' });
  const update = () => {
    wrap.hidden = !installer?.shouldOfferCard();
    if (wrap.hidden) { wrap.replaceChildren(); return; }
    const ios = installer.mode() === 'ios';
    wrap.replaceChildren(
      h('button', { type: 'button', class: 'card glass card--install', onclick: () => startInstall(installer) },
        h('span', { class: 'card__icon' }, icon('install', { size: 30 })),
        h('span', { class: 'card__body' },
          h('span', { class: 'card__title' }, 'App installieren'),
          h('span', { class: 'card__text' }, ios
            ? 'Auf den Home-Bildschirm legen – startet wie eine echte App.'
            : 'Auf den Startbildschirm holen – startet wie eine echte App, ohne Browserleiste.'))),
      h('button', {
        type: 'button', class: 'btn btn--ghost btn--icon install-card__close',
        'aria-label': 'Hinweis zum Installieren ausblenden', title: 'Ausblenden',
        onclick: () => { installer.dismissCard(); showToast('Ausgeblendet – du findest „App installieren“ jederzeit in den Einstellungen.'); },
      }, icon('close', { size: 18 })));
  };
  update();
  return { el: wrap, dispose: installer?.subscribe(update) ?? (() => {}) };
}

function rowHint(mode) {
  if (mode === 'installed') return 'Läuft bereits als App. Viel Spaß!';
  if (mode === 'prompt') return 'Als App auf Handy oder Computer – eigenes Symbol, ohne Browserleiste.';
  if (mode === 'ios') return 'Über „Teilen → Zum Home-Bildschirm“ in Safari – wir zeigen dir, wie.';
  return 'Dein Browser bietet das hier nicht direkt an. Oft geht es im Browsermenü über „App installieren“ oder „Zum Startbildschirm hinzufügen“.';
}

/** Zeile für die Einstellungen: Status + Button. */
export function installRow(installer) {
  const hint = h('span', { class: 'setting__hint' });
  const button = h('button', { type: 'button', class: 'btn btn--primary install-row__btn', onclick: () => startInstall(installer) }, icon('install', { size: 18 }), 'Installieren');
  const update = () => {
    const mode = installer?.mode() ?? 'unavailable';
    hint.textContent = rowHint(mode);
    button.hidden = !(mode === 'prompt' || mode === 'ios');
  };
  update();
  const el = h('div', { class: 'setting' },
    h('div', { class: 'setting__text' }, h('span', { class: 'setting__label' }, 'App installieren'), hint),
    button);
  return { el, dispose: installer?.subscribe(update) ?? (() => {}) };
}
