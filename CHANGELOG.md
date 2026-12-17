# Changelog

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
