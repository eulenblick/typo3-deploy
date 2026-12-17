<?php

declare(strict_types=1);

namespace Deployer;

require __DIR__ . '/vendor/eulenblick/typo3-deploy/recipe/typo3.php';

if (file_exists(__DIR__ . '/deploy.local.php')) {
    require __DIR__ . '/deploy.local.php';
}
