#!/usr/bin/env bash
# Tests of typo3:run_wizards, typo3:report_version and typo3:log_check against localhost.
# usage: tests/tasks/run.sh <path to dep>
set -euo pipefail
DEP=${1:-dep}
here=$(cd "$(dirname "$0")" && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/deploy/.dep" "$tmp/deploy/shared/var/log"
cat > "$tmp/typo3" <<'FAKE'
#!/usr/bin/env bash
echo "$*" >> "$(dirname "$0")/calls.log"
case $1 in
  upgrade:list) printf ' Identifier | Title\n migrateNews | News\n otherWizard | Other\n' ;;
  upgrade:run) [[ $2 == brokenWizard ]] && exit 1; echo "ran $2" ;;
  --version) echo "TYPO3 CMS 13.4.37 (Application Context: Production)" ;;
esac
FAKE
chmod +x "$tmp/typo3"
export TEST_DEPLOY_PATH=$tmp/deploy TEST_FAKE_TYPO3=$tmp/typo3 TEST_WIZARDS_FILE=$tmp/wizards.txt
d() { "$DEP" -f "$here/deploy.php" "$@" local 2>&1; }
fail() { echo "FAIL: $*"; exit 1; }

# no file: nothing runs
d typo3:run_wizards >/dev/null; [[ ! -f $tmp/calls.log ]] || fail "ran without a file"
# listed, pending and not pending
printf '# Kommentar\nmigrateNews\nalreadyDone\n' > "$tmp/wizards.txt"
out=$(d typo3:run_wizards)
grep -q 'upgrade:run migrateNews --confirm all --no-interaction' "$tmp/calls.log" || fail "migrateNews not run"
! grep -q 'upgrade:run alreadyDone' "$tmp/calls.log" || fail "ran a wizard that is not pending"
grep -q '::notice::Upgrade wizard done on local: migrateNews' <<< "$out" || fail "no notice: $out"
grep -q 'alreadyDone is not pending' <<< "$out" || fail "no skip note"
# without a dump no wizard runs
: > "$tmp/calls.log"
printf 'otherWizard\n' > "$tmp/wizards.txt"
if d typo3:run_wizards -o db_dump_failed=true >/dev/null; then fail "wizard ran without a dump"; fi
! grep -q 'upgrade:run' "$tmp/calls.log" || fail "upgrade:run called without a dump"
# a failing wizard stops the deploy
printf 'brokenWizard\n' > "$tmp/wizards.txt"
sed -i 's/ otherWizard | Other/ otherWizard | Other\n brokenWizard | Broken/' "$tmp/typo3"
if d typo3:run_wizards >/dev/null; then fail "failing wizard did not stop"; fi
# invalid identifier stops
printf 'bad;rm -rf /\n' > "$tmp/wizards.txt"
if d typo3:run_wizards >/dev/null; then fail "invalid identifier accepted"; fi
# version
d typo3:report_version | grep -q '::notice::TYPO3 live on local: 13.4.37' || fail "no version notice"
# log check: one new error, one old one
printf '%s [ERROR] request="a" component="X": Neu 4711\n%s [ERROR] request="a" component="X": Alt\n' \
  "$(date -R)" "$(date -R -d '-2 days')" > "$tmp/deploy/shared/var/log/typo3_abc.log"
out=$(d typo3:log_check -o log_since="$(date +%s -d '-1 hour')")
grep -q '::warning::TYPO3 log local since the deploy: 1x ERROR Neu N' <<< "$out" || fail "log warning missing: $out"
! grep -q 'Alt' <<< "$out" || fail "old entry reported"
echo "tasks: ok"
