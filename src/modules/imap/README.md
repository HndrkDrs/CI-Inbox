# IMAP-Modul

Abruf und Parsing eingehender Mails. Reines PHP über
[`directorytree/imapengine`](https://github.com/DirectoryTree/ImapEngine) (MIT),
**ohne** `ext-imap` (seit PHP 8.4 nicht mehr im PHP-Kern).

## Bausteine

| Klasse | Aufgabe |
|---|---|
| `ImapClientInterface` / `ImapClient` | Verbindung (SSL 993, STARTTLS 143, unverschlüsselt), Ordner, UIDs suchen, Nachrichten im Block holen, Flags/Keywords setzen. Liest mit `BODY.PEEK`, Mails bleiben ungelesen |
| `ImapMessageInterface` / `ImapMessage` | Sicht auf eine Nachricht. MIME-Dekodierung (Zeichensätze, RFC 2047/2231) macht ImapEngine; alle Strings sind UTF-8, Message-IDs in der Form `<id@host>` |
| `Parser\EmailParser` | Header, Body, Anhänge, Threading-Infos → `ParsedEmail`; HTML durch HTMLPurifier, Text bereinigt. `parseRawEmail()` parst eine `.eml`-Datei |
| `Sanitizer\HtmlSanitizer`, `TextSanitizer` | XSS-Schutz, gültiges UTF-8, Steuerzeichen |
| `Manager\ThreadManager` | Threading-Hilfen auf `ParsedEmail`-Listen |

Der eigentliche Import liegt in `App\Services\ImapSyncService` (Batches, Threading,
Duplikate, Anhänge über `AttachmentStorage`) und wird vom Webcron aufgerufen.

## Verbindung

```php
$client = $container->get(ImapClientInterface::class);
$client->connect('imap.example.org', 993, 'team@example.org', $password, ssl: true, validateCert: true);
$client->selectFolder('INBOX');

$uids = $client->search('UNKEYWORD CI-Synced');          // ALL, UNSEEN, KEYWORD x, ...
foreach ($client->getMessagesByUids(array_slice($uids, 0, 50)) as $message) {
    $parsed = $parser->parseMessage($message);
}
$client->addKeywordToMany($uids, 'CI-Synced');
$client->disconnect();
```

Port 143 mit `ssl: true` nutzt STARTTLS, jeder andere Port implizites TLS.
`IMAP_VALIDATE_CERT=false` in `.env` schaltet die Zertifikatsprüfung global ab
(nur für selbstsignierte Testserver), sonst pro Konto in Admin > IMAP.

## Tests

`tests/unit/Modules/ImapMessageParsingTest.php` (echte RFC-822-Mails, ohne Server)
und `tests/unit/Services/ImapSyncServiceTest.php` (Import gegen ein Fake-Postfach).
Für einen echten Server siehe „IMAP lokal testen“ in `docs/development.md`.
