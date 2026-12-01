<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use DailyPass\App;
use DailyPass\Config;

$config = Config::fromEnv();
(new App($config))->handle();
