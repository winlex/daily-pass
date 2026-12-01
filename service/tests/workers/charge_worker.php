<?php

declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';
require __DIR__ . '/../TestSupport.php';

use DailyPass\Tests\TestContext;

$dbPath = getenv('TEST_DB_PATH');
$marker = getenv('TEST_MARKER');
if (!is_string($dbPath) || $dbPath === '' || !is_string($marker) || $marker === '') {
    fwrite(STDERR, "TEST_DB_PATH and TEST_MARKER are required\n");
    exit(2);
}

$context = new TestContext($dbPath);
$context->carrier->onDebit = static function () use ($marker): void {
    file_put_contents($marker, 'started');
    usleep(1_000_000);
};

$result = $context->chargeService->charge('tel:1000000010', '2026-12-01');
fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL);
