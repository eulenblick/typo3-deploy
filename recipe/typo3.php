<?php

declare(strict_types=1);

/*
 * TYPO3 deployment recipe of Eulenblick, https://github.com/eulenblick/typo3-deploy
 *
 * Loaded from the project's deploy.php. Everything project specific comes from
 * the .env that the workflow writes (hosts, paths, PHP binary) or from the
 * project's deploy.local.php. Run dep from the project root.
 */

namespace Deployer;

// Include base recipes
require 'recipe/common.php';
require 'contrib/cachetool.php';
require 'contrib/rsync.php';

// Load environment variables from .env if available
$envFile = getcwd() . '/.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue; // Skip comments
        if (strpos($line, '=') !== false) {
            putenv(trim($line));
        }
    }
}

// Configure hosts from environment variables
host('production')
    ->set('hostname', getenv('SSH_HOST') ?: '')
    ->set('remote_user', getenv('SSH_USER') ?: '')
    ->set('port', (string)(getenv('SSH_PORT') ?: 22))
    ->set('deploy_path', getenv('DEPLOY_PATH') ?: '');

// Optional: Staging host (uses same credentials with different deploy path)
if ((string)(getenv('DEPLOY_PATH_STAGING') ?: '') !== '') {
    host('staging')
        ->set('hostname', getenv('SSH_HOST') ?: '')
        ->set('remote_user', getenv('SSH_USER') ?: '')
        ->set('port', (string)(getenv('SSH_PORT') ?: 22))
        ->set('deploy_path', getenv('DEPLOY_PATH_STAGING') ?: '');
}

set('http_user', getenv('HTTP_USER') ?: '');
set('http_group', getenv('HTTP_GROUP') ?: '');

// Pin the PHP binary used for TYPO3 CLI calls. On Hetzner Managed
// Webhosting the system default "php" still resolves to a legacy
// PHP 7.x build sometimes that TYPO3 v14 refuses to bootstrap. Hetzner names
// versioned PHP binaries WITHOUT a dot: /usr/bin/php84 (= 8.4),
// /usr/bin/php83 (= 8.3), …, plus optional ".wrp.cli" wrappers that
// apply customer-side INI overrides. Override TYPO3_CLI_PHP via env
// / GitHub Secrets when the host uses a different naming scheme or
// when you want to opt into the wrapper variant.
set('bin/php', getenv('TYPO3_CLI_PHP') ?: 'php84');
set('typo3_cli_memory_limit', getenv('TYPO3_CLI_MEMORY_LIMIT') ?: '512M');
set('bin/typo3', '{{bin/php}} -d memory_limit={{typo3_cli_memory_limit}} {{release_path}}/vendor/bin/typo3');

// Set maximum number of releases
set('keep_releases', 5);

// Database dumps in shared/ to keep, counting the one of this deploy
set('keep_db_backups', 3);

// The reference index takes minutes to rebuild and only changes when records are written past the
// DataHandler (SQL migrations, upgrade wizards, new relation fields). A nightly scheduler task keeps it
// current; rebuild it during a deploy only on request: dep deploy production -o update_refindex=true
set('update_refindex', false);

// Since updating the ReferenceIndex takes a very long time for some projects, this value must be increased.
set('default_timeout', 1200); // 20 minutes instead of the standard 5 minutes

// Set TYPO3 docroot
set('typo3_webroot', 'public');

// Set shared directories
$sharedDirectories = [
    '{{typo3_webroot}}/fileadmin',
    '{{typo3_webroot}}/typo3temp',
    'Bewerbungen',
    // Logs survive the deploy; config/system/additional.php rotates them daily
    'var/log',
    // eb_tracking datacenter IP list survives the deploy (ebtracking:update-ip-ranges)
    'var/eb_tracking',
    // TYPO3 docs (Deployment): locks and file sessions must be the same for old and new
    // release, otherwise both run the scheduler or lose sessions while switching.
    'var/lock',
    'var/session',
];
set('shared_dirs', $sharedDirectories);

// Set shared files
$sharedFiles = [
    '.env',
    'config/system/settings.php',
    '{{typo3_webroot}}/.htaccess',
    '{{typo3_webroot}}/.user.ini',
];
set('shared_files', $sharedFiles);

// Define all rsync excludes
$exclude = [
    // OS specific files
    '.DS_Store',
    'Thumbs.db',
    // Project specific files and directories
    '.ddev',
    '.editorconfig',
    '.fleet',
    '.git*',
    '.idea',
    '.php-cs-fixer.dist.php',
    '.vscode',
    'auth.json',
    'deploy.php',
    'deploy.local.php',
    '.hosts.yml',
    '.gitlab-ci.yml',
    'phpstan.neon',
    'phpunit.xml',
    'README*',
    'rector.php',
    'typoscript-lint.yml',
    '/.deployment',
    '/var',
    '/**/Tests/*',
    'dbv13.sql',
    'fileadmin.tar.gz',
    'README.md',
    'fetchdatabase.sh',
    '/renovate*.json',
    // Build-only (wird in CI genutzt, läuft nicht am Server)
    '.husky',
    '/scripts',
    'vite.config.js',
    'eslint.config.js',
    '.stylelintrc.json',
    '.prettierrc.json',
    '.prettierignore',
    '.browserslistrc',
    // Node.js / Playwright files
    'node_modules',
    'package.json',
    'package-lock.json',
    'playwright.config.ts',
    '/tests/',
    '/test-results/',
    '/playwright-report/',
    '/blob-report/',
    '/playwright/.cache/',
    '.playwright-cli',
    'npm-debug.log*',
    // GitHub Actions
    '.github',
    // CLAUDE.md (development documentation)
    '.claude.md',
    'CLAUDE.md',
    // Environment and sync files (sensitive data)
    '.env',
    '.env.example',
    'config.sh',
    'sync.sh',
    // Development only: project documentation
    '/docs',
    // Migration material (SQL dumps, CSV, old content) stays out of releases
    '/migration',
];

set('rsync_exclude', $exclude);

// Define rsync options. Computed when rsync runs, so deploy.local.php can still
// change shared_dirs, shared_files or rsync_exclude (add('shared_dirs', [...])).
set('rsync', fn () => [
    'exclude' => array_merge(get('shared_dirs'), get('shared_files'), get('rsync_exclude')),
    'exclude-file' => false,
    'include' => [],
    'include-file' => false,
    'filter' => [],
    'filter-file' => false,
    'filter-perdir' => false,
    'flags' => 'az',
    'options' => ['delete'],
    'timeout' => 300,
]);
set('rsync_src', './');

// Mittwald hosts are jailed: /home/www/<user> is a symlink to the jail root,
// so every path derived from {{deploy_path}} crosses a self-referential symlink.
// rsync 3.5.0 runs into the kernel's 40-level limit while resolving it and
// aborts with ELOOP. {{deploy_path}} has to keep that form because the web
// server runs outside the jail and resolves only /home/www/<user>/..., so the
// physical path is used for rsync alone. On a host without a jail pwd -P
// returns the path unchanged, which makes this a no-op there.
set('deploy_path_physical', function () {
    return trim(run('cd {{deploy_path}} && pwd -P'));
});
set('rsync_dest', '{{deploy_path_physical}}/release');

task('rsync:warmup', function () {
    $config = get('rsync');

    $source = '{{deploy_path_physical}}/current';
    $destination = '{{deploy_path_physical}}/release';

    if (test("[ -d $source ]")) {
        run("rsync -{$config['flags']} {{rsync_options}}{{rsync_excludes}}{{rsync_includes}}{{rsync_filter}} $source/ $destination/");
    } else {
        writeln('<comment>No way to warmup rsync.</comment>');
    }
});

// Use rsync to update code during deployment
task('deploy:update_code', function () {
    invoke('rsync:warmup');
    invoke('rsync');
});

// Hetzner runs PHP as FCGI with opcache.revalidate_path=0 in a root-owned
// php.ini (KonsoleH, no override possible). OPcache then validates the entry
// script by the real path it resolved when it compiled it, so after the
// symlink switch every FCGI process keeps running the release it started
// with, including its baked-in __DIR__, until that file changes or the
// process dies (eulenblick go-live 12.09.2026: release 10 answered for
// 17 minutes after release 11 was linked; touching the new release did
// nothing, touching the previous release's index.php switched the workers
// within a second). So give the entry scripts of every other release a
// fresh mtime once the new one is linked: OPcache sees the change, drops the
// entry and compiles current/public/index.php from the new real path.
desc('Touch the entry scripts of the other releases so OPcache recompiles the new one');
task('opcache:touch_other_releases', function () {
    // current_path, not release_path: the latter only exists during a deploy, the task
    // also runs after a rollback.
    $touch = 'for r in {{deploy_path}}/releases/*; do [ "$r" -ef {{current_path}} ] && continue; find "$r/{{typo3_webroot}}" -maxdepth 2 -name "*.php" -exec touch {} + 2>/dev/null; done; true';
    run($touch);
    // A worker that resolved current/ shortly before the switch still holds the
    // previous release in PHP's realpath cache (realpath_cache_ttl = 120 s) and
    // recompiles that tree again on the first touch. Touch once more after the
    // TTL has passed - detached, so the deploy does not wait for it.
    // trap "" HUP instead of nohup: some jailed hosts (viosys) ship no nohup.
    run("sh -c 'trap \"\" HUP; sleep 150; " . $touch . "' < /dev/null > /dev/null 2>&1 &");
});
after('deploy:symlink', 'opcache:touch_other_releases');

desc('Regenerate Composer autoload files on the remote server');
task('composer:dump_autoload', function () {
    run('cd {{release_path}} && {{bin/composer}} dump-autoload --no-scripts --no-dev --optimize');
});

// Note: this task is NOT auto-hooked into deploy:update_code because the
// CI runner already ships an optimised autoloader inside the rsynced
// vendor/ (composer install runs with --optimize-autoloader). Hetzner
// shared hosting also exposes /usr/bin/php as a legacy PHP version that
// makes composer 2.x exit 255 on the remote. Invoke this task manually
// via "dep composer:dump_autoload" when you really need a server-side
// re-dump (e.g. after hand-editing files inside a release).

// TYPO3 tasks
desc('Make database dump');
task('typo3:database:export', function () {
    // Skip on first deployment (no current release yet)
    if (!test('[ -L {{deploy_path}}/current ]')) {
        writeln('<comment>No current release found – skipping database export.</comment>');
        return;
    }

    $timestamp = date('Ymd-His');
    $dumpFile = "{{deploy_path}}/shared/dbbackup-{$timestamp}.sql.gz";

    try {
        // umask 077: the dump holds personal data, only the SSH user may read it.
        run("umask 077 && bash -o pipefail -c '{{bin/typo3}} database:export | gzip > {$dumpFile}'");
    } catch (\Throwable $e) {
        // A partial dump is useless and only fills the disk.
        run("rm -f {$dumpFile}");
        set('db_dump_failed', true);
        // Annotation on the run: a deploy without a dump must not look like a normal one.
        output()->writeln('::warning::No database dump before this deploy on ' . currentHost()->getAlias()
            . ' - schema changes of this run have no backup');
        writeln('<comment>Database export failed (non-fatal): ' . $e->getMessage() . '</comment>');
        return;
    }
    writeln("<info>Database dump: {$dumpFile}</info>");

    // Keep only the newest dumps instead of collecting one per deploy.
    $skip = (int)get('keep_db_backups') + 1;
    run("ls -1t {{deploy_path}}/shared/dbbackup-*.sql* 2>/dev/null | tail -n +{$skip} | xargs -r rm -f --");
});
desc('Flush page caches');
task('typo3:cache_flush', function () {
    run('{{bin/typo3}} cache:flush -g pages');
});

desc('Warm up caches');
task('typo3:cache_warmup', function () {
    run('{{bin/typo3}} cache:warmup');
});

desc('Set up all installed extensions');
task('typo3:extension_setup', function () {
    run('{{bin/typo3}} extension:setup');
});

desc('Fix folder structure');
task('typo3:fix_folder_structure', function () {
    run('{{bin/typo3}} install:fixfolderstructure');
});

desc('Update language files');
task('typo3:language_update', function () {
    // The translation server is sometimes slow or down; that must not stop a deploy.
    try {
        run('{{bin/typo3}} language:update');
    } catch (\Throwable $e) {
        writeln('<comment>language:update failed (non-fatal): ' . $e->getMessage() . '</comment>');
    }
});

desc('Update database schema');
task('typo3:update_database', function () {
    run("{{bin/typo3}} database:updateschema '*.add,*.change'");
});

// Hints after the schema update. Not fatal, but visible: GitHub shows lines starting
// with ::warning:: as annotations on the run. The scheduler list is filtered on the
// server, because task arguments can hold tokens and must not end up in the CI log.
desc('Warn about pending upgrade wizards');
task('typo3:check_wizards', function () {
    $list = run('{{bin/typo3}} upgrade:list --no-ansi 2>&1 || true');
    if (!str_contains($list, 'No wizards available')) {
        output()->writeln('::warning::TYPO3 upgrade wizards pending on ' . currentHost()->getAlias()
            . ' - run them by hand: dep typo3:upgrade_all ' . currentHost()->getAlias());
        writeln($list);
    }
});

desc('Warn when no scheduler task rebuilds the reference index');
task('typo3:check_refindex_task', function () {
    $count = (int)trim(run("{{bin/typo3}} scheduler:list --no-ansi 2>/dev/null | tr -d '\\n' | grep -o 'referenceindex:update' | wc -l || true"));
    if ($count === 0) {
        output()->writeln('::warning::No scheduler task runs referenceindex:update on ' . currentHost()->getAlias()
            . ' - the deploy no longer rebuilds it (set update_refindex or add the task).');
    }
});

desc('Update reference index');
task('typo3:update_reference_index', function () {
    run("{{bin/typo3}} referenceindex:update");
});

// Wizards named in the project file config/upgrade-wizards.txt (one identifier per
// line, # for comments) run before the switch, after the schema update. The file
// is part of the reviewed commit, so merging it approves exactly these wizards.
// A wizard that is no longer pending is skipped; a failing one stops the deploy
// before the switch. Without a database dump no wizard runs.
set('upgrade_wizards_file', 'config/upgrade-wizards.txt');
set('db_dump_failed', false);

desc('Run the upgrade wizards listed in config/upgrade-wizards.txt');
task('typo3:run_wizards', function () {
    $file = get('upgrade_wizards_file');
    if (!is_file($file)) {
        return;
    }
    $ids = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim(preg_replace('/#.*/', '', $line));
        if ($line !== '') {
            if (!preg_match('/^[A-Za-z0-9_\\\\.-]+$/', $line)) {
                throw new \RuntimeException("Invalid wizard identifier in $file: $line");
            }
            $ids[] = $line;
        }
    }
    if (!$ids) {
        return;
    }
    $pending = run('{{bin/typo3}} upgrade:list --no-ansi 2>&1 || true');
    $todo = array_values(array_filter($ids, fn ($id) => str_contains($pending, $id)));
    foreach (array_diff($ids, $todo) as $id) {
        writeln("<comment>Wizard $id is not pending, skipped.</comment>");
    }
    if (!$todo) {
        return;
    }
    if (get('db_dump_failed')) {
        throw new \RuntimeException('No database dump - wizards not run: ' . implode(', ', $todo));
    }
    foreach ($todo as $id) {
        run('{{bin/typo3}} upgrade:run ' . escapeshellarg($id) . ' --confirm all --no-interaction');
        output()->writeln('::notice::Upgrade wizard done on ' . currentHost()->getAlias() . ': ' . $id);
    }
});

// The core version the new release runs, measured on the server, as an annotation.
desc('Report the TYPO3 version of the new release');
task('typo3:report_version', function () {
    $v = trim(run('{{bin/typo3}} --version --no-ansi 2>/dev/null | head -1 || true'));
    if (preg_match('/(\d+\.\d+\.\d+)/', $v, $m)) {
        output()->writeln('::notice::TYPO3 live on ' . currentHost()->getAlias() . ': ' . $m[1]);
    }
});

// ERROR and worse in the TYPO3 log since log_since (epoch), grouped, as warnings.
// Called by the workflow after the checks; it never fails the deploy.
set('log_since', '0');
desc('Warn about new errors in the TYPO3 log since log_since');
task('typo3:log_check', function () {
    $script = '{{deploy_path}}/.dep/log-alerts.sh';
    upload(__DIR__ . '/../scripts/log-alerts.sh', $script);
    $out = run('bash ' . $script . ' {{deploy_path}}/shared {{log_since}} ' . escapeshellarg(get('bin/php')) . ' 2>&1 || true');
    $n = 0;
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/^(\d+) ((EMERGENCY|ALERT|CRITICAL|ERROR) .*)$/', $line, $m) && (int)$m[1] > 0) {
            output()->writeln('::warning::TYPO3 log ' . currentHost()->getAlias() . ' since the deploy: '
                . $m[1] . 'x ' . str_replace(['%', "\r"], ['%25', ''], $m[2]));
            $n++;
        }
    }
    writeln($n ? "<comment>$n error groups in the TYPO3 log since the deploy.</comment>"
        : '<info>No errors in the TYPO3 log since the deploy.</info>');
});

desc('Execute upgrade wizards');
task('typo3:upgrade_all', function () {
    // Manual only ("dep typo3:upgrade_all production"), not hooked into deploy.
    run('{{bin/typo3}} upgrade:run all --confirm all');
});

task('correct_permissions', function () {
    run('find {{release_path}} -type d -not -path "{{release_path}}/vendor/bin*" -print0 | xargs -0 chmod 0755');
    run('find {{release_path}} -type f -not -path "{{release_path}}/vendor/bin*" -print0 | xargs -0 chmod 0644');
});

// A shared file that does not exist in shared/ yet would be created empty by
// deploy:shared (rsync leaves it out of the release). For a .htaccess that means
// a broken site. So fill it once from the live release - or, on a first deploy,
// from the repo state that rsync would have shipped.
desc('Fill missing shared files from the live release or the repository');
task('deploy:seed_shared_files', function () {
    foreach (get('shared_files') as $file) {
        $shared = "{{deploy_path}}/shared/$file";
        if (test("[ -e $shared ]")) {
            continue;
        }
        if (test("[ -f {{deploy_path}}/current/$file ]")) {
            run("mkdir -p $(dirname $shared) && cp -pL {{deploy_path}}/current/$file $shared");
            writeln("<comment>Seeded $file from the live release.</comment>");
        } elseif (file_exists(parse($file)) && !str_starts_with(parse($file), '.env') && !str_contains($file, 'settings.php')) {
            run("mkdir -p $(dirname $shared)");
            upload(parse($file), $shared);
            writeln("<comment>Seeded $file from the repository.</comment>");
        }
    }
});
before('deploy:shared', 'deploy:seed_shared_files');

// The check after the deploy (smoke/check.mjs) takes the sites from the live
// release on the server, not from the repository: some projects keep
// config/sites in shared/ or per instance. A site is only checked if it answers
// with 2xx now, before the deploy. Sites still under construction or behind a
// password stay out, a site new in this release joins on the next deploy.
// Runs only when the workflow sets SMOKE_SITES_FILE (production).
desc('Collect the live site URLs for the check after the deploy');
task('typo3:collect_sites', function () {
    $file = getenv('SMOKE_SITES_FILE');
    if (!$file) {
        return;
    }
    $bases = run("cat {{deploy_path}}/current/config/sites/*/config.yaml 2>/dev/null | sed -n 's/^base:[[:space:]]*//p' || true");
    $urls = [];
    foreach (preg_split('/\R/', $bases) as $line) {
        $url = trim(preg_replace('/\s+#.*$/', '', $line), " \t'\"");
        if (preg_match('#^https?://[^\s/]+#', $url) && !in_array($url, $urls, true)) {
            $urls[] = $url;
        }
    }
    $live = [];
    foreach ($urls as $url) {
        $status = runLocally('curl -s -o /dev/null -L --max-time 20 -w "%{http_code}" ' . escapeshellarg($url) . ' || true');
        if (preg_match('/^2\d\d$/', trim($status))) {
            $live[] = $url;
        } else {
            writeln("<comment>Not checked after the deploy, answers HTTP " . trim($status) . " now: $url</comment>");
        }
    }
    file_put_contents($file, implode("\n", $live) . ($live ? "\n" : ''));
    writeln(sprintf('<info>%d of %d sites will be checked after the deploy.</info>', count($live), count($urls)));
});
after('deploy:setup', 'typo3:collect_sites');

// Register TYPO3 tasks. Named tasks, so deploy.local.php can hook in with
// before()/after() on any of them, e.g. after('typo3:update_database', 'my:task').
desc('TYPO3 steps before the symlink switch');
task('typo3:before_symlink', function () {
    // 1. Backup-Operationen
    invoke('typo3:database:export');

    // 2. Strukturelle Änderungen
    invoke('typo3:fix_folder_structure');
    invoke('correct_permissions');

    // 3. Extensions und Datenbank
    invoke('typo3:extension_setup');
    invoke('typo3:update_database');
    invoke('typo3:run_wizards');

    // 5. Datenoperationen
    if (filter_var(get('update_refindex'), FILTER_VALIDATE_BOOLEAN)) {
        invoke('typo3:update_reference_index');
    }
    invoke('typo3:language_update');
    invoke('typo3:check_wizards');
    invoke('typo3:check_refindex_task');

    // 6. Cache-Operationen vor dem Symlink
    invoke('typo3:cache_warmup');
});
before('deploy:symlink', 'typo3:before_symlink');

// Cache-Operationen nach dem Symlink
after('deploy:symlink', 'typo3:cache_flush');
after('deploy:symlink', 'typo3:report_version');

// Main deployment task
desc('Deploy TYPO3 project');
task('deploy', [
    'deploy:prepare',
    'deploy:publish',
]);

// PHP workers that still run the old release (realpath cache, up to ~150 s after
// the switch) render pages with the old Vite manifest and write them into the
// page cache for 24 h. Flush the page cache again once all workers have
// switched. Detached, so the deploy does not wait for it.
desc('Flush the page cache again after all PHP workers run the new release');
task('typo3:cache_flush_late', function () {
    run("sh -c 'trap \"\" HUP; sleep 160; {{bin/php}} -d memory_limit={{typo3_cli_memory_limit}} {{current_path}}/vendor/bin/typo3 cache:flush -g pages' < /dev/null > {{deploy_path}}/.dep/cache_flush_late.log 2>&1 &");
});
after('deploy:symlink', 'typo3:cache_flush_late');

// Vite file names carry a content hash, and rsync --delete drops the files of the
// last build. HTML cached before the deploy (page cache, browsers and proxies keep
// it up to 24 h) still points to them. Copy the files of the live release's
// manifest into the new release, without overwriting, so those pages keep their
// CSS and JS. Only the live manifest is read, so older builds do not pile up.
desc('Keep the Vite assets of the live release for pages cached before the deploy');
task('vite:keep_previous_assets', function () {
    $from = '{{deploy_path}}/current/{{typo3_webroot}}/_assets/vite';
    $to = '{{release_path}}/{{typo3_webroot}}/_assets/vite';
    if (!test("[ -f $from/.vite/manifest.json ] && [ -d $to/assets ]")) {
        writeln('<comment>No Vite manifest in the live release, nothing to keep.</comment>');
        return;
    }
    $copy = 'cd ' . $from . ' && grep -oE \'"assets/[^"]+"\' .vite/manifest.json | tr -d \'"\' | sort -u'
        . ' | while read -r f; do for x in "$f" "$f.br" "$f.gz"; do'
        . ' [ -f "$x" ] && [ ! -e "' . $to . '/$x" ] && cp -p "$x" "' . $to . '/$x"; done; done; true';
    run($copy);
});
after('deploy:update_code', 'vite:keep_previous_assets');

// Unlock on failed deployment
after('deploy:failed', 'deploy:unlock');

// After a rollback the same OPcache and page cache problems apply as after a deploy.
desc('Flush the page cache of the release that is live after a rollback');
task('typo3:cache_flush_current', function () {
    run('{{bin/php}} -d memory_limit={{typo3_cli_memory_limit}} {{current_path}}/vendor/bin/typo3 cache:flush -g pages');
});
after('rollback', 'opcache:touch_other_releases');
after('rollback', 'typo3:cache_flush_current');
