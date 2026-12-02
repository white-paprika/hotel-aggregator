<?php

declare(strict_types=1);

namespace Supplier4Sim\Support;

interface Sleeper
{
    public function sleepMs(int $milliseconds): void;
}
