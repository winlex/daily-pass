<?php

declare(strict_types=1);

// There are no static assets: every request goes through the application so the
// same validation and JSON error handling applies. The built-in server also uses
// this file as its single entry point.
require __DIR__ . '/index.php';
