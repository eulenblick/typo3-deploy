# typo3-deploy

Mit diesem Repository bringen wir bei Eulenblick die TYPO3-Websites unserer Kundinnen und Kunden live. Es enthält das Deployer-Rezept, den GitHub-Workflow, den jedes Projekt aufruft, und eine Prüfung, die nach jedem Live-Gang im Browser nachsieht, ob die Seite läuft.

Lange hatte jedes Projekt seine eigene Kopie davon. Jede Kopie entstand mit dem Projekt und bekam die Verbesserungen, die zu ihrer Zeit dazukamen: Datenbanksicherungen mit Rotation, feste Host-Keys, der Umgang mit OPcache bei einzelnen Hostern. Im Dezember 2026 haben wir alle 28 Projekte auf einen Stand gebracht. Damit das so bleibt, liegt dieser Stand jetzt hier, an einer Stelle.

## So läuft ein Live-Gang ab

1. Ein Push auf `main` (Live) oder `staging` startet den Workflow im Projekt. Live-Gänge, die jemand vorher abnehmen soll, starten wir stattdessen von Hand.
2. GitHub baut das Projekt: Composer-Pakete, Frontend mit Vite. `composer audit` meldet bekannte Sicherheitslücken in den Paketen als Warnung am Lauf.
3. Deployer legt auf dem Server ein neues Release-Verzeichnis an und überträgt den Build per rsync. Die laufende Seite bleibt davon unberührt.
4. Vor dem Umschalten sichert Deployer die Datenbank (gzip, die letzten drei Stände bleiben), richtet die Extensions ein, ergänzt das Datenbankschema, führt die freigegebenen Upgrade-Wizards aus und wärmt die Caches vor. Scheitert die Sicherung, steht eine Warnung am Lauf.
5. Ein Symlink schaltet die Website auf das neue Release um. Danach leert Deployer den Seiten-Cache und sorgt dafür, dass PHP den neuen Code lädt. Die TYPO3-Version, die jetzt läuft, steht als Hinweis am Lauf (auf dem Server gemessen).
6. Chromium ruft die Startseiten aller Sites und die Funktions-Checks aus dem Monitoring auf. Schlägt eine Prüfung dreimal fehl, schaltet `dep rollback` auf das vorige Release zurück und der Lauf wird rot.
7. Zum Schluss liest Deployer das TYPO3-Log seit dem Start des Deploys. Neue Einträge ab ERROR stehen gruppiert als Warnung am Lauf und in seiner Zusammenfassung. Sie lösen keinen Rollback aus.

Fünf Releases bleiben auf dem Server liegen. Ein Rollback dauert damit wenige Sekunden.

Das Datenbankschema ergänzen wir nur (`*.add`, `*.change`). Spalten und Tabellen löscht der Deploy nie. Upgrade-Wizards laufen nur, wenn ein Commit sie freigibt: Manche bauen Daten um, und das wollen wir vorher sehen. Stehen Wizards offen, zeigt GitHub eine Warnung am Lauf.

### Upgrade-Wizards freigeben

`config/upgrade-wizards.txt` im Projekt nennt je Zeile die Kennung eines Wizards, so wie `typo3 upgrade:list` sie zeigt (`#` leitet einen Kommentar ein). Der nächste Deploy führt jeden genannten Wizard aus, der auf dem Server noch offen ist, nach dem Schema und vor dem Umschalten. Wer den Commit mit der Datei prüft und mergt, gibt damit genau diese Wizards frei. Erledigte Wizards überspringt der Deploy; die Datei darf also stehen bleiben. Scheitert ein Wizard, bricht der Deploy vor dem Umschalten ab und Live bleibt auf dem alten Release, die Datenbank aber nicht unbedingt: Die Sicherung dieses Laufs liegt unter `shared/dbbackup-*.sql.gz`. Ohne Sicherung läuft kein Wizard.

## In ein Projekt einbinden

Das Paket in die `composer.json` des Projekts aufnehmen:

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/eulenblick/typo3-deploy.git",
        "no-api": true
    }
],
"require": {
    "eulenblick/typo3-deploy": "^2.0"
}
```

Die `deploy.php` im Projekt lädt das Rezept und danach die Besonderheiten des Projekts ([examples/deploy.php](examples/deploy.php)):

```php
require __DIR__ . '/vendor/eulenblick/typo3-deploy/recipe/typo3.php';

if (file_exists(__DIR__ . '/deploy.local.php')) {
    require __DIR__ . '/deploy.local.php';
}
```

Der Workflow im Projekt ruft den Workflow aus diesem Repository auf ([examples/deploy.yml](examples/deploy.yml)):

```yaml
permissions:
  contents: read
  id-token: write

jobs:
  deploy:
    uses: eulenblick/typo3-deploy/.github/workflows/deploy.yml@v2.2.0
    secrets: inherit
    with:
      update-refindex: ${{ inputs.update_refindex || false }}
```

`id-token: write` braucht die Prüfung nach dem Deploy, um ihre Checks zu laden (siehe unten).

Renovate hält beide Verweise aktuell und setzt den Workflow auf den Commit der Version fest. Diese Regel in der `renovate.json` des Projekts bringt Workflow und Rezept in einem Pull Request. Den mergt ein Mensch, denn der Merge auf `main` ist ein Live-Deploy:

```json
{
    "description": "Workflow und Rezept von eulenblick/typo3-deploy gemeinsam, ohne Automerge: ein Merge auf main ist ein Live-Deploy",
    "matchPackageNames": ["eulenblick/typo3-deploy"],
    "groupName": "eulenblick/typo3-deploy",
    "enabled": true,
    "automerge": false,
    "minimumReleaseAge": null
}
```

`enabled` hebt `:disableMajorUpdates` für dieses Paket auf. Eine neue Hauptversion braucht oft eine Änderung im Aufruf, das CHANGELOG nennt sie.

## Was ein Projekt einstellt

Zugangsdaten liegen als Secrets im jeweiligen Projekt-Repository.

| Name | Art | Wofür |
|---|---|---|
| `SSH_PRIVATE_KEY`, `SSH_HOST`, `SSH_USER`, `SSH_PORT` | Secret | Zugang zum Server |
| `DEPLOY_PATH`, `DEPLOY_PATH_STAGING` | Secret | Zielverzeichnis Live und Staging; ohne `DEPLOY_PATH_STAGING` gibt es kein Staging |
| `HTTP_USER`, `HTTP_GROUP` | Secret | Benutzer und Gruppe des Webservers |
| `EB_PACKAGES_TOKEN` | Secret | Lesezugriff auf private Pakete bei GitHub |
| `COMPOSER_AUTH`, `DKD_PACKAGIST_TOKEN` | Secret | Zugang zu weiteren Paketquellen |
| `FONTAWESOME_NPM_AUTH_TOKEN` | Secret | FontAwesome Pro im Frontend-Build |
| `SMOKE_HTTP_USER`, `SMOKE_HTTP_PASSWORD` | Secret | Passwortschutz von Staging für die Prüfung |
| `TYPO3_CLI_PHP` | Variable | PHP auf dem Server, wenn es nicht `php84` heißt |
| `SSH_KNOWN_HOSTS` | Variable | feste Host-Keys, siehe unten |
| `SSH_JUMP` | Variable | Verbindung über einen Sprung-Host mit fester Adresse |
| `PRODUCTION_MANUAL` | Variable | `true`: Live nur per „Run workflow“ auf `main` |
| `FRONTEND_BUILD` | Variable | `false`: kein Frontend-Build |
| `SMOKE_URL`, `SMOKE_CHECKS`, `SMOKE_URL_STAGING` | Variable | Prüfung nach dem Deploy, siehe unten |

Für Projekte mit besonderem Aufbau kennt der Workflow diese Eingaben:

| Eingabe | Wofür |
|---|---|
| `update-refindex` | Referenzindex in diesem Lauf neu aufbauen |
| `typo3-cli-php` | PHP auf dem Server, hat Vorrang vor der Variable |
| `private-checkouts` | weitere private Repositories auschecken, je Zeile `owner/repo pfad [ref]` |
| `environment`, `deploy-target`, `dotenv-vars` | mehrere Instanzen aus einem Repository, je Instanz ein GitHub-Environment |
| `before-deploy` | Befehl direkt vor `dep deploy`, mit den Werten der `.env` |
| `php-version`, `node-version` | Versionen im Build, Standard 8.4 und 24 |
| `checks-endpoint` | Quelle der Checks aus Uptime Kuma, leer schaltet sie ab |

## Besonderheiten eines Projekts

Was nur ein Projekt braucht, steht in seiner `deploy.local.php`: zusätzliche geteilte Ordner, eigene Ausschlüsse für rsync, eigene Schritte. Eigene Schritte vor dem Umschalten hängen an `typo3:before_symlink`, dann laufen sie nach dem Schema-Update. Ein Beispiel liegt in [examples/deploy.local.php](examples/deploy.local.php).

Fehlt eine Datei, die das Projekt als geteilte Datei führt (etwa `public/.htaccess`), übernimmt der Deploy sie einmal aus dem laufenden Release. Beim allerersten Deploy kommt sie aus dem Repository.

## Prüfung nach dem Deploy

Chromium ruft nach dem Umschalten jede eingerichtete Adresse auf. Eine Prüfung besteht, wenn die Seite mit 2xx antwortet, keine TYPO3- oder PHP-Fehlerseite zeigt und den erwarteten Begriff enthält.

- Geprüft werden die Startseiten aller Sites, die vor dem Deploy erreichbar waren. Die Liste liest Deployer zu Beginn aus den Site-Configs des laufenden Releases auf dem Server (`current/config/sites`), nicht aus dem Repository. So zählt auch eine Site, die ein Kunde selbst auf Live angelegt hat, oder die Site-Config einer einzelnen Instanz. Eine Site, die vorher nicht mit 2xx antwortet, bleibt draußen: Sie ist noch im Aufbau oder hinter einem Passwort. Eine Site, die mit diesem Release neu dazukommt, ist ab dem nächsten Deploy dabei.
- Dazu kommen die Keyword-Monitore aus unserem Uptime Kuma für die Domains dieser Sites: Suche, Spendenformular, Kontaktseite. So prüft der Deploy vor dem Live-Gang genau das, was das Monitoring danach überwacht. Ein neuer Monitor in Kuma gehört nach spätestens 15 Minuten zur Prüfung. Monitore, die gerade rot sind, bleiben draußen, bis sie wieder grün sind. Eine Website ohne Monitor in Kuma wird nur an ihren Startseiten geprüft. Ist die Liste nicht erreichbar, gilt dasselbe, dazu kommt eine Warnung.
- `SMOKE_URL` nimmt eine weitere Adresse auf. `SMOKE_URL=aus` schaltet die Prüfung ab.
- `SMOKE_CHECKS` ergänzt die Liste aus Kuma um Seiten, die nur das Projekt kennt: Detailseiten, Formulare, `/typo3/`. Das Format ist JSON mit denselben Angaben wie ein Keyword-Monitor: `[{"url": "https://…/news/beispiel", "keyword": "news-single", "label": "News-Detail"}]`. Ohne die Liste aus Kuma läuft die Prüfung mit `checks-endpoint: ''` im Aufruf.
- `SMOKE_URL_STAGING` gilt für Staging, mit Passwortschutz aus `SMOKE_HTTP_USER` und `SMOKE_HTTP_PASSWORD`.

Nach einem Rollback läuft Live auf dem vorigen Release, der Branch trägt aber noch den neuen Stand. Die Zusammenfassung des Laufs sagt das. Den Commit dann zurücknehmen (`git revert`), sonst deployt der nächste Push oder Renovate-Merge den Fehler erneut. Schema-Änderungen nimmt der Rollback nicht zurück.

JavaScript-Fehler im Browser erscheinen als Warnung am Lauf. Ein Rollback lösen sie nicht aus, weil sie oft aus eingebundenen Diensten Dritter stammen.


## Sicherheit

Dieses Repository ist öffentlich. Zugangsdaten, Servernamen und alles, was ein Kundenprojekt ausmacht, stehen in dessen privatem Repository.

Die Host-Keys der Server stehen fest in der Variable `SSH_KNOWN_HOSTS`, im Format `deploy-ziel ssh-ed25519 AAAA…`. Der Deploy bricht ab, bevor er etwas schreibt, wenn sich ein Server mit einem anderen Schlüssel meldet. Ohne die Variable liest `ssh-keyscan` den Schlüssel beim Verbinden.

Die Liste der Checks gibt unser Server nur an Läufe dieses Workflows in der Organisation eulenblick heraus. Der Lauf weist sich mit seinem kurzlebigen OIDC-Token von GitHub aus. Ein gespeichertes Geheimnis braucht dafür keine Seite.

Alle Actions sind auf Commits festgelegt. Änderungen an diesem Repository erreichen ein Projekt erst, wenn Renovate sie dort als Update einspielt.

Das Datenbank-Backup vor jedem Deploy liegt im geteilten Verzeichnis auf dem Server, lesbar nur für den SSH-Benutzer.

## Lokal deployen

```sh
composer global require deployer/deployer:^7
composer install
dep deploy staging
```

Die Zugangsdaten liest das Rezept aus der `.env` im Projektverzeichnis. Dort stehen dieselben Werte, die der Workflow aus den Secrets schreibt.

## Versionen

Wir vergeben Versionen nach [Semantic Versioning](https://semver.org/lang/de/). Was sich geändert hat, steht im [CHANGELOG](CHANGELOG.md).

## Lizenz

MIT, siehe [LICENSE](LICENSE). Wer das Rezept für eigene TYPO3-Projekte nutzen möchte: gern. Es folgt unserer Arbeitsweise. Was bei euch anders läuft, gehört in die `deploy.local.php`.
