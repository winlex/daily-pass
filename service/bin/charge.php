<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use DailyPass\Billing\ChargeRepository;
use DailyPass\Billing\ChargeService;
use DailyPass\Billing\DailyChargeJob;
use DailyPass\Config;
use DailyPass\Database;
use DailyPass\Http\CarrierClient;
use DailyPass\Sms\SmsService;
use DailyPass\Subscription\SubscriberRepository;
use DailyPass\Support\SystemClock;

$config = Config::fromEnv();
$database = new Database($config->dbPath, $config->busyTimeoutMs);
$pdo = $database->pdo();
$clock = new SystemClock();
$subscribers = new SubscriberRepository($pdo);
$charges = new ChargeRepository($pdo);
$carrier = new CarrierClient($config);
$sms = new SmsService($pdo, $carrier, $clock);
$chargeService = new ChargeService($database, $subscribers, $charges, $carrier, $sms, $clock, $config);
$job = new DailyChargeJob($subscribers, $chargeService, $clock, $config);

$day = null;
$forceRetry = false;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--day=')) {
        $day = substr($argument, 6);
    } elseif ($argument === '--force-retry') {
        $forceRetry = true;
    } else {
        fwrite(STDERR, "Unknown argument: {$argument}\n");
        exit(2);
    }
}

$result = $job->run($day, $forceRetry);
fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL);
