<?php

declare(strict_types=1);

namespace Deployer;

// Runs single tasks of the recipe against localhost with a fake TYPO3 CLI
// (tests/tasks/run.sh). Nothing here touches a real installation.
require __DIR__ . '/../../recipe/typo3.php';

localhost('local')
    ->set('deploy_path', getenv('TEST_DEPLOY_PATH'))
    ->set('bin/php', 'php')
    ->set('bin/typo3', getenv('TEST_FAKE_TYPO3'));
set('upgrade_wizards_file', getenv('TEST_WIZARDS_FILE'));
