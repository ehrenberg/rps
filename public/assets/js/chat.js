// Lobby-Chat (Turnier): DOM-freie Helfer. Grenzen = RPS_CHAT_MAX / RPS_CHAT_MAX_CODEPOINTS in public/src/validate.php.
import { cleanName, truncateText } from './settings.js';

export const CHAT_MAX = 200;
export const CHAT_MAX_CODEPOINTS = 600;
/** Server erlaubt 1 Nachricht pro 2 Sekunden und Spieler. */
export const CHAT_COOLDOWN_MS = 2000;

/** Eingabe auf die Server-Grenzen kürzen (beim Tippen, ohne zu bereinigen). */
export const limitChat = (raw) => truncateText(raw, CHAT_MAX, CHAT_MAX_CODEPOINTS);

/** Text so säubern, wie der Server ihn speichern würde; '' = nichts zu senden. */
export function prepareChat(raw) {
  return limitChat(cleanName(raw)).replace(/ +$/, '');
}

/** Neue Nachrichten seit lastId (aufsteigend). */
export function newChatMessages(list, lastId) {
  return (list ?? []).filter((m) => m.id > lastId).sort((a, b) => a.id - b.id);
}

/** Uhrzeit „19:42“ aus Unix-Sekunden (lokale Zeit). */
export function chatTime(t) {
  const d = new Date(t * 1000);
  return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
}
