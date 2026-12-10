// Online-Raum (#code): Einladung → Lobby → Arena (Duell) bzw. Turnierbaum ↔ Arena (Turnier).
// Hält den Poller; die Unteransichten bekommen nur Zustände und melden Aktionen zurück.
import { h, replaceChildren } from './dom.js';
import { confirmDialog } from './components.js';
import { showError, showToast } from './toast.js';
import { inviteView } from './invite.js';
import { lobbyView } from './lobby.js';
import { bracketView } from './bracket-view.js';
import { mountArena } from './arena-screen.js';
import { api, createPoller, createRoomSession, RECONNECT_TEXT, HTTP, StateHandlerError } from '../net.js';
import { createOnlineOpponent, newReactions, maxReactionId } from '../online-opponent.js';
import { tournamentRole, roundTitle, tournamentKey } from '../bracket.js';
import { decideRoute, leaveClearsSession, myRunningMatch } from '../room-flow.js';
import { summaryFromState } from '../rooms.js';
import { VARIANT_NAMES } from '../rules.js';
import { recordTournament, recordMatch } from '../stats.js';
import { hrefFor } from '../router.js';
import { detectEvents } from '../watcher.js';
import * as fx from '../fx.js';
import * as audio from '../audio.js';

export const title = 'Online-Raum';

/**
 * @param {{ params, settings, announce, navigate, onHiddenEvent?:(ev:{code,kind,key,text,title})=>void }} o
 *   onHiddenEvent: Ereignis im gerade offenen Raum, während der Tab im Hintergrund ist
 *   (z. B. Turnierstart in der Lobby) → Ton, Tab-Titel, System-Benachrichtigung.
 *   push: Web-Push-Anmeldung je Raum (main.js), damit Meldungen auch bei eingefrorener Seite ankommen.
 */
export function render({ params, settings, announce, navigate, onHiddenEvent = null, push = null }) {
  const { code } = params;
  const session = createRoomSession();
  const root = h('div', { class: 'room' });
  let sub = null;        // { kind, el, focus, update?, dispose, matchId? }
  let poller = null;
  let creds = session.get(code);
  let lastState = null;
  let reconnectToast = null;
  let lastReactionId = null;
  let dismissedMatch = null; // Turnier: Arena dieses Matches wurde Richtung Baum verlassen
  let disposed = false;
  let stateErrorToast = null; // Anzeige-Fehler (onState warf) – einmal zeigen bis zur Erholung
  let leaving = false;

  function show(next) {
    sub?.dispose?.();
    sub = next;
    fx.clear?.();
    replaceChildren(root, next.el);
    window.scrollTo(0, 0);
    next.focus?.();
  }

  // ─── Aktionen ───
  async function leaveRoom() {
    const ok = await confirmDialog({
      title: 'Raum verlassen?',
      text: lastState?.status === 'running' ? 'Ein laufendes Match zählt dann als verloren.' : 'Du kannst später über den Link wieder beitreten.',
      confirmLabel: 'Verlassen', danger: true,
    });
    if (!ok || leaving || !creds) return;
    leaving = true;
    const running = myRunningMatch(lastState, creds.me);
    let failure = null;
    try { await api('leave', { code, token: creds.token }); } catch (err) { failure = err; }
    leaving = false;
    // Bei Netz-/Serverfehler bleibt der Platz (sonst wäre man ausgesperrt, obwohl man noch drin ist)
    if (!leaveClearsSession(failure)) { showError(failure); return; }
    // Wie im Dialog versprochen: ein laufendes Match zählt als verloren (höchstens einmal)
    if (!failure && running && !session.wasRecorded(code, running.recordId)) {
      recordMatch({ mode: running.mode, result: 'l' });
    }
    session.clear(code);
    navigate(hrefFor('home'));
  }

  /** „Menü“/„Zurück“ in der Arena: bei laufendem eigenem Match erst nachfragen. */
  function confirmMenu(e) {
    if (!myRunningMatch(lastState, creds?.me)) return;
    e?.preventDefault();
    confirmDialog({
      title: 'Match verlassen?',
      text: 'Du bist noch im Match – wirklich gehen? Du kannst über den Link zurückkehren.',
      confirmLabel: 'Zum Menü',
    }).then((ok) => { if (ok) navigate(hrefFor('home')); });
  }

  const act = (action, params = {}) => api(action, { code, token: creds.token, ...params })
    .then(() => poller?.poke())
    .catch((err) => { if (err.status !== HTTP.TOO_MANY) showError(err); });

  /** Konfetti beim Turniersieg nur einmal je Turnier (auch über Reloads). */
  const celebration = {
    done: (key) => session.wasRecorded(code, `confetti:${key}`),
    mark: (key) => session.markRecorded(code, `confetti:${key}`),
  };

  // ─── Unteransichten ───
  function showArena(state, matchId) {
    const kind = state.type;
    const adapter = createOnlineOpponent({
      code, token: creds.token, me: creds.me, kind, state, matchId,
      apiFn: api, session, poke: () => poller?.poke(),
    });
    const roundIdx = (state.bracket ?? []).findIndex((r) => r.includes(matchId));
    const modeLabel = kind === 'duel'
      ? `Online · ${VARIANT_NAMES[state.variant]} · Best of ${state.bestOf}`
      : `${roundTitle(roundIdx, state.bracket.length)} · Best of ${state.bestOf}`; // Turnierrunde nur hier
    const arena = mountArena({
      adapter, settings, announce, modeLabel,
      myName: state.players.find((p) => p.id === creds.me)?.name,
      againLabel: kind === 'duel' ? 'Revanche' : 'Zum Turnierbaum',
      onAgain: kind === 'duel' ? undefined : () => { dismissedMatch = adapter.matchId; route(lastState); },
      onLeave: leaveRoom,
      onMenu: confirmMenu,
    });
    show({
      kind: 'arena', matchId: adapter.matchId, el: arena.el, focus: arena.focus,
      update: (s) => adapter.update(s),
      online: (map) => adapter.updateOnline(map),
      dispose: () => arena.dispose(),
    });
  }

  /** Lobby-Chat: true, wenn gesendet (dann wird das Eingabefeld geleert). */
  const sendChat = (text) => api('chat', { code, token: creds.token, text })
    .then(() => { poller?.poke(); return true; })
    .catch((err) => { showError(err); return false; });

  function showLobby(state) {
    const v = lobbyView({
      state, me: creds.me, code, onStart: () => act('start'), onLeave: leaveRoom, announce,
      onChat: sendChat, onReact: (emoji) => act('react', { emoji }),
      onNotifyEnabled: () => { if (creds) push?.room(code, creds.token); },
    });
    show({ kind: 'lobby', ...v });
  }

  function showBracket(state) {
    const v = bracketView({
      state, me: creds.me,
      onReact: (emoji) => act('react', { emoji }),
      onRestart: () => act('start'),
      onPlay: () => { dismissedMatch = null; route(lastState); },
      onLeave: leaveRoom,
      celebration,
      announce,
    });
    show({ kind: 'bracket', ...v });
  }

  /** Reaktionen außerhalb der Arena (Baum/Lobby) schweben über den Bildschirm. */
  function floatReactions(state) {
    const fresh = lastReactionId === null ? [] : newReactions(state.reactions, lastReactionId);
    lastReactionId = Math.max(lastReactionId ?? 0, maxReactionId(state.reactions));
    if (sub?.kind === 'arena') return; // Arena-Adapter zeigt selbst
    for (const r of fresh) {
      if (r.from === creds.me) continue;
      fx.floatEmoji(r.emoji, {});
      audio.play('pop');
    }
  }

  function recordTournamentEnd(state) {
    if (state.type !== 'tournament' || state.status !== 'finished') return;
    const key = tournamentKey(state);
    const role = tournamentRole(state, creds.me);
    if (role === 'spectator' || session.wasRecorded(code, key)) return;
    session.markRecorded(code, key);
    recordTournament({ won: state.champion === creds.me });
  }

  /** „Meine Spiele“: Kurzfassung merken (der Wächter meldet später nur, was hier noch nicht zu sehen war). */
  function remember(state) {
    const me = creds.me;
    const summary = summaryFromState(state, me);
    const self = state.players?.find((p) => p.id === me);
    const host = state.players?.find((p) => p.id === state.host)?.name ?? null;
    const stage = state.type === 'tournament' && state.status === 'running' && state.round && state.bracket?.length
      ? roundTitle(state.round - 1, state.bracket.length) : null;
    const hidden = document.visibilityState === 'hidden';
    let top = null;
    session.store.update(code, (e) => {
      if (e.token !== creds.token) return undefined;
      // Im Hintergrund-Tab sieht niemand den Raum – wie der Wächter einmal Bescheid sagen
      const fresh = hidden && onHiddenEvent ? detectEvents(e.summary, summary, { notified: e.notified }) : [];
      top = fresh[0] ?? null;
      return {
        ...e, summary, type: state.type, variant: state.variant, bestOf: state.bestOf, host,
        opponent: summary.opponent ?? e.opponent, stage,
        role: self?.spectator ? 'spectator' : state.host === me ? 'host' : 'player',
        notified: fresh.length ? [...(e.notified ?? []), ...fresh.map((x) => x.key)] : e.notified,
        alerts: [], opened: Date.now(),
      };
    });
    if (top) {
      try { onHiddenEvent({ code, ...top }); } catch (err) { console.error(err); }
    }
  }

  function route(state) {
    if (!state || disposed) return;
    if (state.type === 'tournament' && state.status !== 'lobby') recordTournamentEnd(state);
    const next = decideRoute(state, { me: creds.me, shown: sub, dismissedMatch });
    if (!next.fresh) sub.update(state);
    else if (next.view === 'lobby') showLobby(state);
    else if (next.view === 'bracket') showBracket(state);
    else {
      if (next.toast) showToast(next.toast, { kind: 'success' });
      if (state.type === 'duel') audio.play('join');
      showArena(state, next.matchId);
    }
    poller.setMode(next.mode);
  }

  // ─── Verbindung ───
  function connect() {
    replaceChildren(root, h('div', { class: 'room__loading' }, h('div', { class: 'spinner', 'aria-hidden': 'true' }), h('p', {}, 'Verbinde mit dem Raum …')));
    poller = createPoller({
      code, token: creds.token,
      onState: (state) => {
        if (!lastState) push?.room(code, creds.token); // einmal je Verbindung; ohne Erlaubnis passiert nichts
        lastState = state;
        remember(state);
        route(state);
        floatReactions(state);
        stateErrorToast?.close();
        stateErrorToast = null;
      },
      onOnline: (map) => sub?.online?.(map),
      onError: (err, { fatal }) => {
        if (err instanceof StateHandlerError) {
          stateErrorToast ??= showToast(err.message, { kind: 'error', duration: 0 });
          return;
        }
        if (!fatal) return;
        // 403: Platz ungültig → neu beitreten; 404: Raum weg → Einladungsseite zeigt „nicht gefunden“
        session.clear(code);
        creds = null;
        if (err.status === HTTP.FORBIDDEN) showToast('Dein Platz in diesem Raum gilt nicht mehr – bitte neu beitreten.', { kind: 'error' });
        showInvite();
      },
      onConnection: (ok) => {
        reconnectToast?.close();
        reconnectToast = ok ? null : showToast(RECONNECT_TEXT, { kind: 'error', duration: 0 });
      },
    });
    poller.start();
  }

  function showInvite() {
    const v = inviteView({
      code, settings, announce,
      onJoined: ({ token, me, spectator }) => {
        session.set(code, { token, me, role: spectator ? 'spectator' : 'player' });
        creds = { token, me };
        connect();
      },
    });
    show({ kind: 'invite', ...v });
  }

  const onVisible = () => { if (document.visibilityState === 'visible') poller?.poke(); };
  document.addEventListener('visibilitychange', onVisible);

  if (creds) {
    session.store.markOpened(code);
    connect();
  }
  else showInvite();

  return {
    el: root,
    focus: () => sub?.focus?.(),
    dispose() {
      disposed = true;
      document.removeEventListener('visibilitychange', onVisible);
      poller?.stop();
      sub?.dispose?.();
      reconnectToast?.close();
      stateErrorToast?.close();
    },
  };
}
