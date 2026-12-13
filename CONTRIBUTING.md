# Mitmachen

Beiträge sind willkommen, auch mit KI-Unterstützung.

1. Lokal einrichten: [docs/development.md](docs/development.md)
2. Branch anlegen, z. B. `fix/login-redirect` oder `feat/label-colors`
3. Kleine, nachvollziehbare Schritte; Grundprinzipien in [`basics.txt`](basics.txt)
4. Vor dem Pull Request: `composer test` und `composer analyse` müssen grün sein
5. Pull Request mit kurzer Beschreibung: was, warum, wie getestet

## Checkliste für Pull Requests

- [ ] `declare(strict_types=1)`, Typen, PSR-12
- [ ] Logik im Service, Datenbank über Repository, Controller dünn
- [ ] Neue Tabelle/Spalte als idempotente Migration
- [ ] Test für neues Verhalten oder behobenen Fehler (`tests/unit/`)
- [ ] Läuft weiter auf Shared Hosting: kein Build-Schritt, kein CDN, keine Shell nötig
- [ ] Doku angepasst, wenn sich Installation, Konfiguration oder API ändern (`docs/`)

## Fehler und Sicherheitslücken

Fehler bitte als [Issue](https://github.com/hndrk-fegko/CI-Inbox/issues) melden. Sicherheitslücken bitte nicht öffentlich, sondern vertraulich an den Maintainer (Kontakt im [README](README.md)).
