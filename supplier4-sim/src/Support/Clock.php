<?php

declare(strict_types=1);

namespace Supplier4Sim\Support;

interface Clock
{
    public function now(): int;
}
