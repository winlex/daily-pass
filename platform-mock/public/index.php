<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use PlatformMock\Config;
use PlatformMock\MockApp;

$config = Config::fromEnv();
(new MockApp($config))->handle();
