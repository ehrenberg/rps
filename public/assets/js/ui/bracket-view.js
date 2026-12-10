// Turnierbaum: Runden-Spalten mit Live-Status, eigenes Match hervorgehoben, Reaktionen, Siegerehrung.
import { h, replaceChildren } from './dom.js';
import { icon } from './icons.js';
import { screenLayout } from './components.js';
import { lobbyChat } from './lobby-chat.js';
import { buildBracket, readView, VIEW_KEY, tournamentRole, tournamentKey, myLiveMatchId, shouldScrollToMatch } from '../bracket.js';
import { VARIANT_NAMES } from '../rules.js';
import { singleFlight } from '../throttle.js';
import { safeStorage } from '../settings.js';
import * as fx from '../fx.js';
import * as audio from '../audio.js';
const STATUS_TEXT = Object.freeze({ live: 'läuft', done: 'fertig', bye: 'Freilos', pending: 'wartet' });
const ROLE_TEXT = Object.freeze({
  spectator: 'Du schaust zu – feuere alle an!',
  playing: 'Dein Match läuft!',
  waiting: 'Du bist weiter – warte auf deinen nächsten Gegner …',
  out: 'Ausgeschieden – aber zuschauen macht auch Spaß.',
  champion: 'Du hast das Turnier gewonnen!',
});

function viewToggle(current, onChange) {
  const btns = [['tree', 'Baum'], ['list', 'Liste']].map(([value, label]) => h('button', {
    type: 'button', class: 'seg__btn', 'aria-pressed': String(value === current), dataset: { value },
    onclick: () => {
      for (const b of btns) b.setAttribute('aria-pressed', String(b.dataset.value === value));
      onChange(value);
    },
  }, label));
  return h('div', { class: 'seg', role: 'group', 'aria-label': 'Ansicht' }, btns);
}

/** Fallback ohne Sitzung: nur diese Ansicht merkt sich das Feiern. */
function memoryCelebration() {
  const seen = new Set();
  return { done: (key) => seen.has(key), mark: (key) => seen.add(key) };
}

function slotEl(slot) {
  if (!slot.id) return h('li', { class: 'slot slot--empty' }, h('span', { class: 'slot__name' }, slot.placeholder));
  return h('li', { class: ['slot', slot.won && 'slot--won', slot.me && 'slot--me', slot.left && 'slot--left'] },
    h('span', { class: 'slot__name' }, slot.name),
    slot.score !== null ? h('span', { class: 'slot__score' }, String(slot.score)) : null);
}

/** Vorlesetext je Platz: „Anna (du) 2, weiter“. */
function slotText(s) {
  if (!s.id) return s.placeholder;
  return [s.name, s.me ? '(du)' : null, s.score !== null ? String(s.score) : null, s.won ? 'weiter' : null, s.left ? 'hat verlassen' : null]
    .filter(Boolean).join(' ');
}

function matchEl(m) {
  return h('li', { class: ['bmatch', `bmatch--${m.status}`, m.mine && 'bmatch--mine'], 'aria-label': `${m.label}: ${m.slots.map(slotText).join(' gegen ')}, ${STATUS_TEXT[m.status]}${m.note ? `, ${m.note}` : ''}${m.mine ? ', dein Match' : ''}` },
    h('div', { class: 'bmatch__head' }, h('span', {}, m.label), h('span', { class: `bmatch__badge bmatch__badge--${m.status}` }, STATUS_TEXT[m.status])),
    h('ol', { class: 'bmatch__slots' }, m.slots.map(slotEl)),
    m.note ? h('p', { class: 'bmatch__note' }, m.note) : null);
}

/** Freilose einer Runde: wer kampflos weiter ist (statt leerer „Spiele“ gegen niemanden). */
function byesEl(byes) {
  if (!byes.length) return null;
  return h('li', { class: 'bbyes' },
    h('span', { class: 'bbyes__title' }, 'Freilos – kampflos weiter'),
    h('span', { class: 'bbyes__names' }, byes.map((b) => (b.me ? `${b.name} (du)` : b.name)).join(', ')));
}

/**
 * @param {{ state, me, onReact:(emoji)=>void, onChat?:(text:string)=>Promise<boolean>, onRestart:()=>Promise|void, onPlay:()=>void, onLeave:()=>void,
 *           announce?:(text:string)=>void, celebration?:{ done(key:string):boolean, mark(key:string):void } }} o
 *   celebration: merkt sich (pro Raum, über Reloads hinweg) die schon gefeierten Turniere
 */
export function bracketView({ state: initial, me, onReact, onChat = null, onRestart, onPlay, onLeave, announce = null, celebration = memoryCelebration() }) {
  const { el, body, heading } = screenLayout({
    id: 'bracket', title: 'Turnier',
    subtitle: `${VARIANT_NAMES[initial.variant]} · Best of ${initial.bestOf}`,
  });
  // Kein role=status: der Inhalt wird bei jeder Zustandsversion neu gebaut; Änderungen der Rolle werden einzeln angesagt.
  const role = h('div', { class: 'bracket__role glass' });
  let lastRole = tournamentRole(initial, me);
  const storage = safeStorage();
  const tree = h('div', { class: ['bracket', readView(storage) === 'list' && 'bracket--list'], role: 'region', tabindex: '0', 'aria-label': 'Turnierbaum' });
  const toggle = viewToggle(readView(storage), (value) => {
    storage.setItem(VIEW_KEY, value);
    tree.classList.toggle('bracket--list', value === 'list');
  });
  const help = h('p', { class: 'bracket__help muted' },
    `Wer sein Spiel gewinnt (✓), kommt in die nächste Runde. Ein Spiel gewinnt, wer zuerst ${Math.ceil(initial.bestOf / 2)} Runden holt.`);
  const chat = lobbyChat({ me, onSend: onChat ?? (async () => false), onReact, withInput: Boolean(onChat) });
  const champion = h('div', { class: 'champion', hidden: true });
  const leave = h('button', { type: 'button', class: 'btn btn--ghost', onclick: onLeave }, icon('door', { size: 18 }), 'Turnier verlassen');
  body.append(champion, role, h('div', { class: 'bracket__bar' }, toggle), tree, help, chat.el, h('div', { class: 'lobby__footer' }, leave));
  let scrolledTo; // undefined = noch nie gerendert
  let lastState = initial;
  // „Neues Turnier“ nur einmal anfragen, bis die Antwort da ist
  const restart = singleFlight(() => onRestart(), { onChange: () => update(lastState) });

  function update(state) {
    lastState = state;
    // Neu gebaute Buttons (Zu deinem Match / Neues Turnier) übernehmen den Fokus – kein Fokusverlust beim Polling.
    const refocus = [role, champion].find((c) => c.contains(document.activeElement));
    const b = buildBracket(state, me);
    const r = tournamentRole(state, me);
    if (r !== lastRole && r !== 'champion') announce?.(ROLE_TEXT[r]);
    lastRole = r;
    replaceChildren(role,
      h('p', { class: 'bracket__role-text' }, ROLE_TEXT[r]),
      r === 'playing' ? h('button', { type: 'button', class: 'btn btn--primary', onclick: onPlay }, icon('duel', { size: 18 }), 'Zu deinem Match') : null);
    replaceChildren(tree, b.rounds.map((round) => h('section', { class: ['bround', round.index + 1 === state.round && state.status === 'running' && 'bround--current'] },
      h('h2', { class: 'bround__title' }, round.title),
      h('ol', { class: 'bround__matches' }, round.matches.map(matchEl), byesEl(round.byes)))));
    chat.update(state);
    // Nur beim ersten Rendern bzw. wenn sich mein Match ändert – nicht bei jeder Version
    const liveId = myLiveMatchId(b);
    if (shouldScrollToMatch(scrolledTo, liveId)) {
      tree.querySelector('.bmatch--mine.bmatch--live')?.scrollIntoView?.({ block: 'nearest', inline: 'center' });
    }
    scrolledTo = liveId;

    champion.hidden = !b.champion && state.status !== 'finished';
    if (state.status === 'finished') {
      const isHost = state.host === me;
      replaceChildren(champion,
        h('div', { class: 'champion__cup', 'aria-hidden': 'true' }, '🏆'),
        h('p', { class: 'champion__label' }, 'Turniersieg'),
        h('h2', { class: 'champion__name' }, b.champion ? b.champion.name : 'Kein Sieger'),
        h('p', { class: 'champion__text' }, b.champion?.id === me ? 'Das bist du! Unschlagbar.' : 'Herzlichen Glückwunsch!'),
        isHost
          ? h('button', { type: 'button', class: 'btn btn--primary btn--lg', disabled: restart.busy, onclick: () => restart() }, icon('replay'), 'Neues Turnier')
          : h('p', { class: 'muted' }, 'Der Host kann ein neues Turnier mit allen starten.'));
      const key = tournamentKey(state);
      if (b.champion && !celebration.done(key)) {
        announce?.(b.champion.id === me ? 'Du hast das Turnier gewonnen!' : `${b.champion.name} gewinnt das Turnier!`);
        celebration.mark(key);
        fx.confetti({});
        audio.play(b.champion.id === me ? 'matchWin' : 'win');
      }
    }
    if (refocus) (refocus.querySelector('button:not([disabled])') ?? heading).focus({ preventScroll: true });
  }
  update(initial);
  return { el, focus: () => heading.focus({ preventScroll: true }), update, dispose() {} };
}
