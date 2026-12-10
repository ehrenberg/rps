// Turnier-Chat (Lobby und Turnierbaum): Nachrichtenliste (role=log), Eingabe, Emoji-Reaktionen.
// Nachrichten werden nur ergänzt/entfernt (nicht neu gebaut): Scrollposition und Vorlesen bleiben ruhig.
import { h, replaceChildren } from './dom.js';
import { icon } from './icons.js';
import { reactionBar } from './reaction-bar.js';
import { singleFlight, createCooldown } from '../throttle.js';
import { CHAT_COOLDOWN_MS, limitChat, prepareChat, chatTime } from '../chat.js';

const STICK_PX = 24; // so nah am Ende → neue Nachrichten scrollen mit

/**
 * @param {{ me:string, onSend:(text:string)=>Promise<boolean>, onReact:(emoji:string)=>void, withInput?:boolean }} o
 * @returns {{ el:HTMLElement, update(state):void }}
 */
export function lobbyChat({ me, onSend, onReact, withInput = true }) {
  const log = h('ol', { class: 'chat__log', role: 'log', 'aria-live': 'polite', 'aria-label': 'Chatnachrichten', tabindex: '0' });
  const empty = h('p', { class: 'chat__empty muted' }, 'Noch ist es still – sag Hallo! 👋');
  const input = h('input', {
    class: 'input chat__input', type: 'text', 'aria-label': 'Nachricht', placeholder: 'Nachricht …',
    autocomplete: 'off', enterkeyhint: 'send',
  });
  const button = h('button', { type: 'submit', class: 'btn btn--primary chat__send' },
    icon('send', { size: 20 }), h('span', { class: 'visually-hidden' }, 'Senden'));
  const cooldown = createCooldown(CHAT_COOLDOWN_MS, { onChange: () => sync() });
  const send = singleFlight(async (text) => {
    if (await onSend(text)) {
      input.value = '';
      sync();
    }
  }, { onChange: () => sync() });
  function sync() {
    button.disabled = send.busy || cooldown.active || prepareChat(input.value) === '';
  }
  input.addEventListener('input', (e) => {
    if (e.isComposing) return;
    const limited = limitChat(input.value);
    if (limited !== input.value) input.value = limited;
    sync();
  });
  const form = h('form', {
    class: 'chat__form',
    onsubmit: (e) => {
      e.preventDefault();
      const text = prepareChat(input.value);
      if (text === '' || send.busy || !cooldown.take()) return;
      send(text);
    },
  }, h('div', { class: 'input-wrap' }, icon('chat'), input), button);
  const reactions = reactionBar({ onReact }).el;
  const el = h('section', { class: 'panel glass chat', 'aria-labelledby': 'chat-title' },
    h('h2', { class: 'panel__title', id: 'chat-title' }, 'Chat'),
    empty, log, withInput ? form : null,
    h('p', { class: 'chat__react-label muted', 'aria-hidden': 'true' }, withInput ? 'Oder reagiere:' : 'Reagiere:'),
    reactions);
  sync();

  const shown = new Map(); // id → <li>
  function messageEl(m) {
    const mine = m.from === me;
    return h('li', { class: ['chat__msg', mine && 'chat__msg--me'] },
      h('span', { class: 'chat__meta' },
        h('span', { class: 'chat__name' }, mine ? 'du' : m.name),
        h('time', { class: 'chat__time', datetime: new Date(m.t * 1000).toISOString() }, chatTime(m.t))),
      h('span', { class: 'chat__text' }, m.text));
  }

  function update(state) {
    const list = state.chat ?? [];
    const atBottom = log.scrollHeight - log.scrollTop - log.clientHeight <= STICK_PX;
    const ids = new Set(list.map((m) => m.id));
    for (const [id, li] of shown) if (!ids.has(id)) { li.remove(); shown.delete(id); }
    let addedMine = false;
    for (const m of [...list].sort((a, b) => a.id - b.id)) {
      if (shown.has(m.id)) continue;
      const li = messageEl(m);
      shown.set(m.id, li);
      log.append(li);
      addedMine ||= m.from === me;
    }
    if (list.length === 0) replaceChildren(log);
    empty.hidden = list.length > 0;
    log.hidden = list.length === 0;
    if (atBottom || addedMine) log.scrollTop = log.scrollHeight;
  }

  return { el, update };
}
