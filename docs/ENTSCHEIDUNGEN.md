# Entscheidungen

Format: Datum – Entscheidung – Begründung. Neue Einträge unten anhängen.

### 2026-11-24 – Hochwertiges 2D statt Three.js-3D
**Entscheidung:** SVG-Hände + CSS/Web-Animations + Canvas-Partikel, keine Grafik-Bibliothek.
**Begründung:** Keine externen Abhängigkeiten nötig (Datenschutz, kein CDN), kleine Ladegröße,
läuft flüssig auf schwachen Handys, alles ohne Build-Schritt wartbar. Ein Three.js-Modus mit
3D-Händen bräuchte gute Handmodelle und ~600 KB JS. Kann später als optionaler Modus
nachgerüstet werden (Three.js dann selbst gehostet in `assets/vendor/`).
*Basti kann das jederzeit umentscheiden.*

### 2026-11-24 – PHP + SQLite + Polling
**Begründung:** Netcup Webhosting bietet PHP, aber kein Node und keine dauerhaften WebSockets.
SQLite braucht keine Einrichtung einer MySQL-Datenbank und ist für einige gleichzeitige Räume
schnell genug. Raumzustand als ein JSON-Blob pro Raum + `BEGIN IMMEDIATE` hält die Logik einfach.

### 2026-11-24 – Kein Build-Schritt, Vanilla JS mit ES-Modulen
**Begründung:** Upload per FTP soll genügen. Moderne Browser können ES-Module nativ.

### 2026-11-24 – Commit-Reveal trotz vertrauenswürdigem Server
**Begründung:** Gewünscht als sichtbares Fairness-Feature. Schützt außerdem davor, dass der
Zug in Polling-Antworten oder DevTools auftaucht, bevor der Gegner gewählt hat.

### 2026-11-24 – Token in sessionStorage, keine Cookies
**Begründung:** Keine Cookies gewünscht. sessionStorage überlebt Reload, ist aber pro Tab.

### 2026-11-24 – Sounds synthetisiert statt Audiodateien
**Begründung:** Keine Lizenzfragen, keine Downloads, frei klanglich anpassbar.

### 2026-11-24 – Turnier als K.-o.-System
**Begründung:** Spannender als Jeder-gegen-jeden, kurze Dauer, gut als Baum darstellbar.

### 2026-11-24 – Docker für Entwicklung und Tests, gitleaks von Anfang an
**Entscheidung:** Lokale Umgebung per `docker compose` (Apache 2.4 + PHP 8.1 mit aktiver
`.htaccess`, CLI-Container für Tests, gitleaks-Container). Pre-Commit-Hook scannt jeden Commit
mit gitleaks, lintet PHP auf 8.1 und führt die JS-Tests aus.
**Begründung:** Wunsch von Basti. Reproduzierbar auf jedem Rechner, testet gegen die
Produktions-Mindestversion statt gegen die zufällig installierte PHP-Version und prüft CSP,
Header und Zugriffssperren schon lokal. Produktion bleibt unverändert: `public/` per FTP.

### 2026-11-24 – Beide decken nicht auf → Runde wird wiederholt
**Entscheidung:** Läuft die 20-s-Frist ab, ohne dass einer der beiden aufgedeckt hat, zählt die
Runde nicht (`w: -1, f: true`). Deckt nur einer nicht auf, verliert er die Runde.
**Begründung:** Ein gemeinsamer Verbindungsabbruch soll niemanden bestrafen. Wer dauerhaft weg
ist, wird über `claim` (Gegner > 45 s offline) erledigt.

### 2026-11-24 – Turnier: Sieger rücken sofort nach
**Entscheidung:** Ein Turniermatch startet, sobald seine beiden Vorgänger entschieden sind –
nicht erst, wenn die ganze Runde fertig ist. Der komplette Baum (`bracket`) steht ab Start fest.
Gegangene verlieren automatisch, Zuschauer werden beim nächsten Turnier Teilnehmer.
**Begründung:** Weniger Wartezeit für schnelle Spieler, und das Frontend kann den Baum von
Anfang an vollständig zeichnen.

### 2026-11-24 – Sicherheits-Review: Maßnahmen
**Entscheidung:** Nach einem unabhängigen Security-Review (keine kritischen/hohen Befunde):
- Raumlimit gegen DoS gehärtet: verwaiste Lobbys werden nach 60 min gelöscht; bei vollem Limit
  verdrängt `create` zuerst inaktive Lobbys (≥ 10 min), Zählen + Einfügen in einer Transaktion.
- Kein synchrones `VACUUM` mehr, stattdessen `auto_vacuum = INCREMENTAL` + `incremental_vacuum`;
  `history` pro Match auf 50 Einträge begrenzt (älteste Unentschieden werden verdichtet).
- Wahl-Frist 60 s im Duell, sobald der Gegner gewählt hat; Turniermatches warten ohne automatische Frist.
- Namen: unsichtbare Füllzeichen (Hangul-Filler, Braille-Leerzeichen u. a.) raus, alle Leerraumarten
  → ein Leerzeichen, ZWJ nur zwischen Emoji, NFC falls `intl` vorhanden.
- Räume werden **24 h nach Erstellung** hart gelöscht (nicht erst 24 h nach letzter Änderung),
  `secure_delete = ON`. *(Abgelöst am 2026-12-06, siehe „Räume leben bis Ende oder Inaktivität“.)*
- Raumcodes bleiben 6 Zeichen.
**Begründung:** Kurze Links sind ein Kernfeature. Enumeration ist durch die kurze Lebensdauer von
Lobbys entschärft, und das Token schützt die Plätze – ein erratener Code erlaubt nur Beitritt/Zuschauen.

### 2026-11-24 – Barrierefreiheit: Regeln für UI-Code
**Entscheidung:**
- Fokus wird als `outline` (3 px Gold, Versatz 3 px) gezeigt, nicht als `box-shadow` – eigene Schatten
  (Primär-Button, gewählte Option, Karten) haben den Ring sonst unsichtbar überschrieben.
- Screenreader-Ansagen über **eine** Live-Region (`announce`): Rundenergebnis, Matchende, Start einer Frist,
  Gegner hat gewählt/offline/verlassen, Beitritte in der Lobby, Turnier-Rolle und -Sieger. Kein Countdown,
  kein Sekunden-Ticker, keine `role=status`-Container, die beim Polling neu gebaut werden.
- In-Page-Anker (Skip-Link `#app`) sind keine Route: `main.js` fängt den Skip-Link ab und behält bei
  `#id` eines vorhandenen Elements den laufenden Screen.
- Touch-Ziele mindestens 44 × 44 px (`--tap-min`); `aria-label` nur auf Elementen mit passender Rolle,
  sonst sichtbaren Text plus `.visually-hidden`.
- axe-core wird **nicht** ins Repo aufgenommen; `tests/e2e/a11y.test.mjs` injiziert es per `AXE_PATH`.
**Begründung:** WCAG 2.1 AA ohne neue Abhängigkeiten in `public/`; Ansagen informativ, aber nicht geschwätzig.

### 2026-11-24 – Automatisches Deployment per GitHub Actions und SSH
**Entscheidung:** Statt FTP-Upload von Hand rollt `.github/workflows/deploy.yml` jeden grünen Push auf `main`
aus: Paket mit `scripts/dist.sh`, `tar` über SSH nach `releases/<Zeitstempel>`, `current` als Document Root
atomar umstellen, Datenbank in `shared/data`. Gleiche Secret-Namen und gleiches Environment (`WebHosting`)
wie bei Wunschstern. Der FTP-Weg bleibt als Rückfall dokumentiert.
**Begründung:** Ein Verfahren für beide Projekte auf demselben netcup-Webspace; atomare Releases mit Rückrollen,
alte Dateien bleiben nicht liegen, die Datenbank übersteht jedes Deployment. Auf dem Server braucht es weiterhin
nur PHP + SQLite (bash/tar nutzt nur die SSH-Sitzung beim Ausrollen).

### 2026-11-24 – Screens nachladen, Start-Graph per modulepreload
**Entscheidung:** `main.js` importiert nur die Startseite statisch; alle anderen Screens kommen per
`import()` und werden nach dem ersten Rendern im Leerlauf vorgeladen. `index.html` lädt genau den
statischen Start-Graphen per `modulepreload` (Test: `tests/js/preload.test.js`).
**Begründung:** Gemessen (375×812, DPR 3, CPU 4×, 150 ms RTT, 1,6 Mbit/s): Startseite sichtbar nach
1,2 s statt 2,1 s, 20 statt 41 Requests bis dahin. Kein Build-Schritt nötig.

### 2026-11-24 – „Meine Spiele“: Plätze in localStorage, Benachrichtigung beim Beitritt
**Entscheidung (Basti):** Raum-Tokens liegen in `localStorage` (`rps.rooms.v1`) statt `sessionStorage`,
Einträge verfallen nach 24 h (wie die Räume auf dem Server). Eine Liste „Meine Spiele“ zeigt alle offenen
Räume; ein Hintergrund-Wächter fragt sie per Sammel-Action `watch` ab und benachrichtigt, wenn ein Gegner
beitritt oder ein Turnier-Match startet: Toast mit Sprung-Button + Sound, Badge, blinkender Tab-Titel und –
nach einmaliger Zustimmung – System-Benachrichtigung (Notification API, ohne Service Worker).
**Begründung:** Bisher war ein wartendes Spiel nach einem Abstecher in die Einstellungen „weg“ (nur per Link
wiederzufinden), und mehrere parallele Spiele waren nicht möglich. Konsequenz: Gleicher Link in zweitem Tab =
derselbe Spieler; zum Testen mit zwei Spielern im selben Browser ein privates Fenster nutzen.
Ersetzt den Eintrag „Token in sessionStorage, keine Cookies“ (Cookies bleiben tabu).

### 2026-12-06 – Räume leben bis Ende oder Inaktivität (statt 24 h)
**Entscheidung (Basti):** Die feste 24-h-Grenze und die 60-min-Regel für Lobbys entfallen. Ein Raum wird gelöscht,
- **24 h nach dem Ende** (Turnier beendet, Duell verlassen oder aktuelles Match vorbei),
- sonst nach **3 Tagen (Duell) bzw. 7 Tagen (Turnier) ohne echte Aktion**,
- spätestens **14 Tage nach Erstellung**.

Als Aktivität zählen nur echte Spielaktionen (alles, was `version` erhöht: Beitritt, Wählen, Aufdecken, Revanche,
Start, Reaktion, Claim, Verlassen) – **nicht** die bloße Anwesenheit (App offen, `seen`). Im Turnier kann man den
Sieg erst beanspruchen, wenn der Gegner > 45 s weg ist **und** das Match seit 24 h bereitsteht (`readyAt`);
im Duell bleibt es bei 45 s. „Meine Spiele“ hat keine eigene 24-h-Grenze mehr und zeigt „läuft ab in …“.
**Begründung:** Einladungen werden verschickt und nicht sofort beantwortet; ein Turnier kann sich über eine Woche
ziehen. Mit 24 h (bzw. 60 min für Lobbys) waren Links oft schon tot, und im Turnier gewann, wer als Erster da war
und 45 s wartete. Datensparsamkeit bleibt gewahrt: beendete und ruhende Räume verschwinden weiterhin von selbst.
Gegen Spam schützt weiter das Raumlimit (5 000) mit Verdrängung inaktiver Lobbys.

### 2026-12-10 – „App installieren“-Button und Service Worker ohne Cache
**Entscheidung (Wunsch Basti):** Startseite (wegklickbar) und Einstellungen bieten „App installieren“ an:
über `beforeinstallprompt` (Chrome/Edge) bzw. auf iPhone/iPad mit einer Anleitung „Teilen → Zum Home-Bildschirm“.
Dazu kommt `public/sw.js` – **ohne fetch-Handler und ohne Cache**, nur für Klicks auf System-Benachrichtigungen.
**Begründung:** Zum Installieren braucht Chrome keinen Service Worker mehr, Android-Chrome zeigt Benachrichtigungen
aber nur über `registration.showNotification()`. Ein Offline-Cache bliebe wegen Assets ohne Hash im Dateinamen
riskant (veraltete Versionen) und brächte wenig, weil Online-Spiele ohnehin Netz brauchen. Ändert den Punkt
„Kein Service Worker“ in DEPLOYMENT.md.

### 2026-12-10 – Lobby-Chat im Turnier
**Entscheidung (Basti):** In der Turnier-Lobby gibt es einen Chat mit kurzen Textnachrichten, dazu die
Emoji-Reaktionen. Abweichung von „kein Freitext-Chat“ im Konzept, bewusst eng gehalten:
- nur im Turnier und nur **vor dem Start** (danach `409`), beim Start wird der Chat **gelöscht**,
- 1–200 Zeichen, bereinigt wie Namen, max. 1 Nachricht pro 2 s, die letzten 50 bleiben,
- Anzeige nur per `textContent`, keine Links/Formatierung; der Raum wird wie gehabt automatisch gelöscht.
**Begründung:** Beim Warten auf den Start will man sich kurz absprechen („Cem kommt gleich“). Moderation bleibt
überschaubar, weil der Chat nur unter Leuten mit Einladungslink stattfindet und nicht dauerhaft gespeichert wird.

### 2026-12-10 – Benachrichtigung beim Turnierstart (ohne Web-Push)
Die Turnier-Lobby bietet die Benachrichtigungs-Erlaubnis an, solange sie fehlt (nicht nur einmalig); „Nein, danke“
gilt pro Raum. Beim Start meldet sich auch der gerade offene Lobby-Tab, wenn er im Hintergrund ist. Auf Android
läuft die Meldung über den Service Worker (`showNotification`), weil `new Notification()` dort nicht erlaubt ist.
**Bewusst kein Web-Push:** Er bräuchte den Push-Dienst des Browser-Herstellers (Google/Mozilla/Apple), dauerhaft
gespeicherte Push-Endpunkte (Kennungen) und VAPID-Schlüssel – das widerspricht Regel 1 und 7. Folge: Gemeldet wird
nur, solange die Seite im Browser offen ist (Hintergrund-Tab genügt; mobile Browser frieren lange ungenutzte Tabs
aber irgendwann ein).

### 2026-12-10 – JS/CSS immer revalidieren (`no-cache`)
Nach einem Deploy zeigte ein normales Neuladen noch bis zu 1 h die alte Version, weil JS/CSS mit
`max-age=3600` aus dem Browser-Cache kamen (Dateinamen ohne Hash). Jetzt `Cache-Control: no-cache`:
Der Browser fragt jedes Mal per ETag/Last-Modified nach, unveränderte Dateien kommen als `304` ohne Inhalt.
Kostet ein paar kleine Anfragen pro Seitenaufruf, dafür ist jeder Deploy sofort sichtbar. Kein Build-Schritt nötig.

### 2026-12-10 – Turnier-Chat auch im Turnierbaum, Baum verständlicher
**Entscheidung (Basti):** Der Chat bleibt nach dem Start erhalten und ist im Turnierbaum weiter nutzbar
(ersetzt dort die einzelne Reaktionsleiste). Er wird nicht mehr beim Start geleert, sondern verschwindet mit dem
Raum (24 h nach Turnierende bzw. nach den Ruhefristen). Grenzen wie bisher (200 Zeichen, 1 pro 2 s, letzte 50).
Baum: Freilose erscheinen nicht mehr als „Spiel gegen Freilos“, sondern als Liste „kampflos weiter“; nur echte
Spiele werden nummeriert; eine erste Runde mit Freilosen heißt „Vorrunde“; Siege ohne normales Ergebnis werden
erklärt (nicht rechtzeitig aufgedeckt / zu lange weg / verlassen). Umschalter „Baum | Liste“ über dem Baum (Standard: Baum, Wahl in `localStorage` unter
`rps.bracketView`); die Liste zeigt die Runden untereinander statt seitlich scrollbar nebeneinander.

erklärt (nicht rechtzeitig aufgedeckt / zu lange weg / verlassen). Unter 40 rem stehen die Runden untereinander
statt seitlich scrollbar nebeneinander.

### 2026-12-10 – Doch echtes Web-Push (Entscheidung Basti)
Ohne Web-Push kam auf dem Handy nichts an: Android friert die Seite ein, sobald der Browser im Hintergrund ist
oder der Bildschirm aus geht. Deshalb jetzt Web-Push nach RFC 8030/8291/8292, **ohne Bibliothek** (`src/push.php`:
VAPID mit openssl, aes128gcm, Versand per curl nach der Antwort, kein Cron nötig).
- Die Push-Adresse ist eine Kennung → bewusste Ausnahme von Regel 7: nur nach Zustimmung, nur je Spielerplatz,
  wird mit dem Raum gelöscht (bzw. sofort bei 404/410 vom Push-Dienst oder beim Ausschalten).
- Der Server spricht mit dem Push-Dienst des Browsers (Mozilla, Google, Apple, Microsoft) – nur mit diesen Hosts
  (Allowlist gegen SSRF). Der Browser selbst lädt weiterhin nichts von fremden Servern (Regel 1 bleibt).
- Inhalt Ende-zu-Ende verschlüsselt; der Push-Dienst sieht nur Zeitpunkt und Größe.
- iPhone: nur in der installierten App (iOS 16.4+). Die Datenschutzerklärung auf bastianswelt.de sollte den
  Push-Dienst erwähnen.
