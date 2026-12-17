# Changelog

## 1.0.0 – 2026-12-17

Erste Version. Sie fasst den Deploy-Stand zusammen, auf den wir an diesem Tag alle TYPO3-Projekte gebracht haben:

- Deployer-Rezept mit Datenbanksicherung (gzip, drei Stände), Schema-Update, Cache-Warmup und OPcache-Auffrischung nach dem Umschalten
- geteilte Ordner `var/log`, `var/lock` und `var/session` nach dem TYPO3-Deployment-Guide
- fehlende geteilte Dateien wie `public/.htaccess` übernimmt der Deploy einmal aus dem laufenden Release
- Warnungen bei offenen Upgrade-Wizards, fehlendem Scheduler-Task für den Referenzindex und Sicherheitshinweisen aus `composer audit`
- Prüfung nach dem Deploy in Chromium mit automatischem Rollback
- feste Host-Keys und optionaler Sprung-Host
