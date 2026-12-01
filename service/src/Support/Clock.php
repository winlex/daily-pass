<?php

declare(strict_types=1);

namespace DailyPass\Support;

interface Clock
{
    public function now(): \DateTimeImmutable;
}
