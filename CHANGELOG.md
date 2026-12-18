# Changelog

## 2.3.0 – 2026-12-18

- Upgrade-Wizards lassen sich im Projekt freigeben: `config/upgrade-wizards.txt` nennt sie, der Deploy führt die noch offenen vor dem Umschalten aus. Ohne Datenbank-Sicherung läuft keiner, ein scheiternder Wizard stoppt den Deploy vor dem Umschalten.
- Scheitert die Datenbank-Sicherung, steht das als Warnung am Lauf (bisher nur im Log).
- Die TYPO3-Version des neuen Releases steht als Hinweis am Lauf, auf dem Server gemessen.
- Neuer Schritt „TYPO3-Log nach dem Deploy“: Einträge ab ERROR seit dem Start des Deploys als Warnung und in der Zusammenfassung, ohne Rollback. Liest auch rotierte Log-Dateien.

## 2.2.0 – 2026-12-17

- `SMOKE_CHECKS` ergänzt die Checks aus Uptime Kuma, statt sie zu ersetzen. Ein Projekt kann damit Seiten mitprüfen lassen, die nur es selbst kennt (Detailseiten, Formulare). Bisher setzte kein Projekt die Variable. Ohne die Checks aus Kuma läuft die Prüfung mit `checks-endpoint: ''` im Aufruf.

## 2.1.1 – 2026-12-17

- Die Warnung aus `composer audit` nennt die betroffenen Pakete statt einer Zahl. GitHub hat die Zahl maskiert, sobald sie dem Wert eines Secrets glich (etwa `SSH_PORT`). Das Log des Schritts listet je Hinweis Paket, Titel und Link.
- Nach einem Rollback steht in der Zusammenfassung des Laufs, dass Live auf dem vorigen Release läuft, der Branch aber den neuen Stand trägt und der Commit zurückgenommen werden muss. Scheitert der Rollback selbst, sagt der Lauf das ausdrücklich.

## 2.1.0 – 2026-12-17

- Die Prüfung nach dem Deploy nimmt die Startseiten aller Sites, die vor dem Deploy erreichbar waren. Die Liste kommt aus den Site-Configs des laufenden Releases auf dem Server (neuer Task `typo3:collect_sites`). Bei Projekten mit mehreren Sites prüft der Deploy damit alle statt einer.
- Checks aus Uptime Kuma lädt die Prüfung für jede dieser Domains.
- `SMOKE_URL` ist nur noch nötig, wenn eine Adresse fehlt. `SMOKE_URL=aus` schaltet die Prüfung ab.

## 2.0.0 – 2026-12-17

Die Prüfung nach dem Deploy holt ihre Checks aus Uptime Kuma.

- Für die Domain aus `SMOKE_URL` lädt sie die Keyword-Monitore, die in Kuma gerade grün sind. Neue Monitore gehören damit ohne Zutun zur Prüfung. `SMOKE_CHECKS` ersetzt die Liste weiterhin.
- Der Lauf weist sich dabei mit dem OIDC-Token von GitHub aus. **Bruch:** Der Workflow im Projekt muss `id-token: write` freigeben, siehe [examples/deploy.yml](examples/deploy.yml). Ohne die Freigabe startet der Lauf nicht.
- neue Eingabe `checks-endpoint`
- `actions/checkout` 7.0.1, `actions/cache` 6.1.0, `actions/setup-node` 7.2.0 (Node 24)

## 1.0.0 – 2026-12-17

Erste Version. Sie fasst den Deploy-Stand zusammen, auf den wir an diesem Tag alle TYPO3-Projekte gebracht haben:

- Deployer-Rezept mit Datenbanksicherung (gzip, drei Stände), Schema-Update, Cache-Warmup und OPcache-Auffrischung nach dem Umschalten
- geteilte Ordner `var/log`, `var/lock` und `var/session` nach dem TYPO3-Deployment-Guide
- fehlende geteilte Dateien wie `public/.htaccess` übernimmt der Deploy einmal aus dem laufenden Release
- Warnungen bei offenen Upgrade-Wizards, fehlendem Scheduler-Task für den Referenzindex und Sicherheitshinweisen aus `composer audit`
- Prüfung nach dem Deploy in Chromium mit automatischem Rollback
- feste Host-Keys und optionaler Sprung-Host
