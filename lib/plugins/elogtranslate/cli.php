#!/usr/bin/env php
<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$options = getopt('', ['dry-run', 'force', 'limit::']);
$dryRun = array_key_exists('dry-run', $options);
$force = array_key_exists('force', $options);
$overrideLimit = isset($options['limit']) && ctype_digit((string)$options['limit'])
    ? max(1, (int)$options['limit'])
    : null;

if (!defined('DOKU_INC')) {
    define('DOKU_INC', dirname(__DIR__, 3) . '/');
}
define('NOSESSION', true);
require_once DOKU_INC . 'inc/init.php';

global $conf, $USERINFO;
$_SERVER['REMOTE_USER'] = 'scheduler';
$USERINFO['grps'] = ['admin'];
$conf['superuser'] = trim((string)($conf['superuser'] ?? '') . ',scheduler', ',');
$lockDir = rtrim((string)($conf['tmpdir'] ?? sys_get_temp_dir()), '/');
@mkdir($lockDir, 0700, true);
$lockHandle = @fopen($lockDir . '/elogtranslate_batch.lock', 'c');
if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "[elogtranslate] Another pre-translation batch is already running; skipping.\n");
    exit(0);
}

try {
    $plugin = plugin_load('helper', 'elogtranslate');
    if (!$plugin) {
        fwrite(STDERR, "[elogtranslate] Helper plugin could not be loaded.\n");
        exit(1);
    }
    $summary = $plugin->runBatchPretranslation(
        static function (string $line): void {
            echo '[' . gmdate('H:i:s') . '] ' . $line . PHP_EOL;
        },
        $overrideLimit,
        $dryRun,
        $force
    );
    echo json_encode($summary, JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
