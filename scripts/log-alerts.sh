#!/usr/bin/env bash
# Herkunft: Patch-Runde 17.11.2026 – ein kaputtes Google-News-Template (seit dem v14-Umstieg) und eine im Deploy-
# Übergang gecachte Fehlerseite fielen nur zufällig auf, weil der Smoke-Test das TYPO3-Log nicht sieht.
# usage: ssh <host> "bash -s <docroot|logordner> <seit-epoch> [php]" < log-alerts.sh
# Zählt Einträge der Stufen EMERGENCY/ALERT/CRITICAL/ERROR in typo3_*.log (ohne deprecations) seit <seit-epoch>,
# gruppiert nach Stufe und Meldung (Request-ID, Zahlen und Release-Nummer neutralisiert), dazu das Release, aus dem
# die Einträge kommen. Lauf vor dem Deploy (seit = jetzt − 24 h) und danach (seit = Deploy-Zeit) vergleichen.
# Nur lesend. Ausgabe: "<anzahl> <stufe> <meldung>", danach "release <pfad> <anzahl>". Exit 0, 2 kein Logordner.
set -uo pipefail
ARG=${1:?docroot oder Logordner}; SEIT=${2:?seit-epoch}; PHP=${3:-php}
ARG=${ARG/#\~/$HOME}
DIR=""
for d in "$ARG" "$ARG/var/log" "$ARG/../var/log" "$ARG/../../shared/var/log" "$ARG/typo3temp/var/log"; do
    if compgen -G "$d/typo3_*.log" >/dev/null; then DIR=$d; break; fi
done
[[ -n $DIR ]] || { echo "kein TYPO3-Log unter $ARG gefunden" >&2; exit 2; }
echo "log: $(cd "$DIR" && pwd)"
# Große Logs: nur das Ende lesen (50 MB je Datei reichen für Tage).
# shellcheck disable=SC2016  # PHP-Code, $-Variablen gehören PHP
# Auch rotierte Dateien (typo3_<hash>.log.<suffix>, ggf. .gz): sonst fehlt nach dem Wechsel die Grundlinie.
for f in "$DIR"/typo3_*.log "$DIR"/typo3_*.log.*; do
    [[ -f $f ]] || continue
    case $f in *deprecations*|*solr*) continue ;; esac
    if [[ $f == *.gz ]]; then gzip -dc "$f" 2>/dev/null | tail -c 50000000; else tail -c 50000000 "$f"; fi
done | $PHP -r '
$seit = (int)$argv[1]; $n = []; $rel = [];
while (($l = fgets(STDIN)) !== false) {
    if (!preg_match("/^(\w{3}, \d{2} \w{3} \d{4} \d{2}:\d{2}:\d{2} [+-]\d{4}) \[(EMERGENCY|ALERT|CRITICAL|ERROR)\]/", $l, $m)) continue;
    $t = strtotime($m[1]); if ($t === false || $t < $seit) continue;
    $msg = preg_replace("/^.*?component=\"[^\"]*\":\s*/", "", trim($l));
    $msg = preg_replace("/Request: [0-9a-f]+-?\s*/", "", $msg);
    if (preg_match("#/releases/(\d+)/#", $l, $r)) { $rel["releases/" . $r[1]] = ($rel["releases/" . $r[1]] ?? 0) + 1; }
    // Personenbezug raus: E-Mail-Adressen (auch teilmaskierte) und IPs, bevor die Zeile in Berichte wandert.
    $msg = preg_replace(["/[^\s\"\x27<>]+@[^\s\"\x27<>]+/", "/\b\d{1,3}(\.\d{1,3}){3}\b/"], ["<email>", "<ip>"], $msg);
    $msg = preg_replace(["#/releases/\d+/#", "/\d{3,}/"], ["/releases/N/", "N"], $msg);
    $k = $m[2] . " " . mb_substr($msg, 0, 160);
    $n[$k] = ($n[$k] ?? 0) + 1;
}
arsort($n);
foreach (array_slice($n, 0, 15, true) as $k => $c) echo "$c $k\n";
if (!$n) echo "0 Einträge seit " . date("Y-m-d H:i", $seit) . "\n";
foreach ($rel as $k => $c) echo "release $k $c\n";
' "$SEIT"
