<?php

declare(strict_types=1);

namespace Supplier3Sim\Support;

interface Clock
{
    public function now(): int;
}
