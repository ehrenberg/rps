import { test } from 'node:test';
import assert from 'node:assert/strict';
import { prepareChat, limitChat, newChatMessages, chatTime, CHAT_MAX, CHAT_MAX_CODEPOINTS } from '../../public/assets/js/chat.js';

test('prepareChat: bereinigt wie der Server (Leerraum, Unsichtbares, trimmen)', () => {
  assert.equal(prepareChat('  Hallo\n\tzusammen ​👋 '), 'Hallo zusammen 👋');
  assert.equal(prepareChat(' ​ '), '');
  assert.equal(prepareChat(null), '');
});

test('limitChat: höchstens 200 Grapheme und 600 Codepoints, Emoji bleiben ganz', () => {
  assert.equal(limitChat('a'.repeat(CHAT_MAX + 10)).length, CHAT_MAX);
  // 🏳️‍🌈 = 4 Codepoints → 600 / 4 = 150 ganze Flaggen
  assert.equal(limitChat('🏳️‍🌈'.repeat(CHAT_MAX)), '🏳️‍🌈'.repeat(CHAT_MAX_CODEPOINTS / 4));
});

test('newChatMessages: nur neuere, aufsteigend', () => {
  const list = [{ id: 3 }, { id: 1 }, { id: 2 }];
  assert.deepEqual(newChatMessages(list, 1).map((m) => m.id), [2, 3]);
  assert.deepEqual(newChatMessages(undefined, 0), []);
});

test('chatTime: HH:MM in lokaler Zeit', () => {
  const d = new Date(2026, 11, 10, 9, 5);
  assert.equal(chatTime(d.getTime() / 1000), '09:05');
});
