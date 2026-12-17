<?php

declare(strict_types=1);

namespace Deployer;

// Everything this project needs on top of the recipe. Examples:

// A folder that editors fill on the server and that must survive every deploy
add('shared_dirs', ['{{typo3_webroot}}/downloads']);

// Development material that does not belong on the server
add('rsync_exclude', ['/import']);

// An own step after the schema update, before the new release goes live
desc('Import the job feed once');
task('project:import_jobs', function () {
    run('{{bin/typo3}} jobs:import');
});
after('typo3:before_symlink', 'project:import_jobs');
