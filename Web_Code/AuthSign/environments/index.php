<?php
/**
 * Environments for ./init (same tool as the Yii2 advanced template):
 *
 *   ./init --env=Development --overwrite=All
 *   ./init --env=Production  --overwrite=All
 *
 * It copies the *-local.php configs, the web entry scripts (api/web/index.php,
 * backend/web/index.php) and ./yii. Those files are git-ignored. They read every
 * secret (DB password, Redis password, cookie key, signing key) from environment
 * variables, so nothing secret is generated into or kept in the repository.
 * Runtime dirs are created 0700 by the app itself (SecurePath refuses
 * group/world-writable state dirs), so init does not chmod 0777 anything.
 */
return [
    'Development' => [
        'path' => 'dev',
        'setExecutable' => ['yii'],
    ],
    'Production' => [
        'path' => 'prod',
        'setExecutable' => ['yii'],
    ],
];
