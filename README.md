# RP24 Webspace-Backup

Zieht vollständige Backups (alle Dateien + MySQL/MariaDB-Datenbanken) von einem entfernten Webspace auf deinen eigenen Webspace oder Server – mit Admin-Menü im Browser.

## Installation

1. Den Ordner **`backup/`** per FTP auf deinen Webspace hochladen (dorthin, wo die Backups liegen sollen), z. B. nach `https://www.meinserver.de/backup/`.
2. Im Browser aufrufen: **`https://www.meinserver.de/backup/install.php`**
   - Systemprüfung läuft automatisch
   - Benutzername und Passwort des Administrators sowie Speicherort festlegen → **Jetzt installieren**
   - die `install.php` löscht sich danach selbst
3. Du landest im Admin-Menü unter **`https://www.meinserver.de/backup/`**

## Ersten Backup-Job einrichten (alles im Admin-Menü)

1. **Neuer Job** – Name und Kurzname eintragen, das Token wird automatisch erzeugt → *Job anlegen*
2. **Agent erstellen** – Zugangsdaten der Datenbanken des Quell-Webspace eintragen → *Agent herunterladen*
3. Die heruntergeladene Datei (z. B. `bk-1a2b3c4d.php`) per FTP auf den Webspace hochladen, der **gesichert** werden soll
4. **Job bearbeiten** – die Adresse dieser Datei als *Agent-URL* eintragen, z. B. `https://www.quelle.de/bk-1a2b3c4d.php`
5. In den Job-Details **Verbindung testen**, dann **Jetzt sichern**

## Automatisch per Cronjob

Unter **Einstellungen → Cronjob** steht die fertige Cron-URL mit Kopier-Knopf.

**all-inkl / KAS:** Tools → Cronjobs → neuer Cronjob, alle 5 Minuten, diese URL eintragen.
**Eigener Server:** `*/10 * * * * php /pfad/zu/backup/backup.php run`

Die Übersicht zeigt an, wann sich der Cronjob zuletzt gemeldet hat.

## Benutzer und Rechte

Unter **Benutzer** legst du Zugänge an und weist jedem seine Backups zu (alternativ im Job unter *Zugriff*).

| | Administrator | Benutzer |
|---|---|---|
| Sieht | alle Jobs | nur zugewiesene Backups |
| Jetzt sichern, Verbindung testen | ✓ | ✓ (nur eigene) |
| Snapshots / DB-Dumps herunterladen | ✓ | ✓ (nur eigene) |
| Jobs anlegen/ändern, Agent-URL, Token, Agent erstellen | ✓ | – |
| Snapshots löschen, Backup abbrechen | ✓ | – |
| Benutzer, Einstellungen, Cronjob | ✓ | – |
| Eigenes Passwort ändern (*Mein Konto*) | ✓ | ✓ |

- Jeder Benutzer wählt sein Design (hell oder dunkel) unten in der Seitenleiste oder unter *Mein Konto*. Es wird im Konto gespeichert und gilt bei jeder Anmeldung.
- Benutzer sperren oder ihr Passwort ändern beendet sofort ihre laufende Sitzung.
- Nach 10 falschen Anmeldungen von einer IP ist die Anmeldung 15 Minuten gesperrt.
- Es bleibt immer mindestens ein aktiver Administrator, man kann sich nicht selbst aussperren.
- **Update von einer älteren Version ohne Benutzer:** Das bisherige Passwort gilt danach für den Benutzernamen **admin**.

Alle Jobs laufen über **einen** Cronjob. Jeder Aufruf beginnt reihum bei einem anderen Job, damit bei vielen Webspaces keiner zu kurz kommt.

## E-Mail-Benachrichtigungen

**Einstellungen → E-Mail-Versand:** Absender eintragen und Versandart wählen – *PHP mail()* (ohne weitere Angaben) oder *SMTP* über ein Postfach (all-inkl: Server `wXXXXXXX.kasserver.com`, Port 587 mit STARTTLS oder 465 mit SSL, Benutzer = E-Mail-Adresse). Mit **Test-E-Mail senden** prüfen.

Jeder Benutzer trägt unter **Mein Konto** seine E-Mail-Adresse ein und wählt:

| Einstellung | Benutzer | Administrator |
|---|---|---|
| bei jedem Backup | Mail zu jedem seiner Backups | Mail zu jedem Backup aller Jobs |
| nur bei Fehlern | nur wenn eines seiner Backups fehlschlägt | nur bei Fehlern aller Jobs |
| tägliche Übersicht | – | eine Mail pro Tag mit allen Jobs (Status, letztes Backup, Snapshots, Größe) + sofort bei Fehlern |
| keine E-Mails | – | – |

Die tägliche Übersicht verschickt der Cronjob einmal täglich ab der eingestellten Uhrzeit. Als Fehler gilt ein Backup, das nach allen Wiederholungen abgebrochen wurde – einzelne Wiederholungsversuche lösen keine Mail aus. Ein Versandprotokoll steht unter Einstellungen.

## Admin-Menü

| Bereich | Inhalt |
|---|---|
| Übersicht | alle Jobs mit Status, letztem/nächstem Backup, „Jetzt sichern" |
| Backup-Jobs | Liste, Details mit Snapshots, Downloads (.tar.gz / einzelne DB-Dumps), Protokoll |
| Neuer Job | Job anlegen und bearbeiten, Ausschlüsse, Rhythmus, Aufbewahrung, Job löschen |
| Agent erstellen | fertig konfigurierte Agent-Datei herunterladen (Token, Startordner, IP-Sperre, Datenbanken) |
| Benutzer | Zugänge anlegen, Rolle, Backups zuweisen, sperren, löschen |
| Einstellungen | Cron-URL, E-Mail-Versand, Speicherort, Laufzeit, Feineinstellungen |
| Anleitung | Schritt-für-Schritt-Einrichtung mit Fortschritt, Wiederherstellen, Fehlermeldungen erklärt (Benutzer sehen eine eigene, einfache Anleitung) |
| Mein Konto | Design hell/dunkel, E-Mail-Benachrichtigungen, eigenes Passwort |

## Was gesichert wird

- **Dateien:** jeder Snapshot ist vollständig, übertragen werden aber nur geänderte Dateien. Unveränderte werden per Hardlink übernommen und belegen keinen zusätzlichen Platz.
- **Datenbanken:** Tabellen, Daten, Views, Trigger, Prozeduren und Funktionen als `.sql.gz`
- Abbrüche und Ausfälle werden beim nächsten Aufruf an derselben Stelle fortgesetzt.

## Wiederherstellen

- **Dateien:** Snapshot als `.tar.gz` herunterladen und per FTP zurückspielen
- **Datenbank:** `.sql.gz` in phpMyAdmin importieren oder `gunzip < name.sql.gz | mysql -u USER -p DATENBANK`

## Hinweise

- Dateien direkt im Snapshot-Ordner nicht bearbeiten: wegen der Hardlinks würde die Änderung auch in anderen Snapshots auftauchen.
- Symlinks und nicht lesbare Dateien werden übersprungen und unter „Hinweise" aufgeführt.
- Den Agent immer über `https://` ansprechen. Wird das Token eines Jobs geändert, den Agent neu erstellen und hochladen.
- Voraussetzungen: PHP 7.4 oder neuer mit cURL und zlib (Backup-Seite), mysqli und zlib (Agent).
- Kommandozeile: `php backup.php run [--force] [job]`, `php backup.php status`, `php backup.php test`
- `agent/backup-agent.php` im Paket ist die leere Vorlage für eine manuelle Einrichtung – normalerweise nicht nötig.
