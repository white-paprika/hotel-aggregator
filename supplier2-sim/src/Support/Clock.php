<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

interface Clock
{
    public function now(): int;
}
