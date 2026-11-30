<?php

declare(strict_types=1);

namespace Supplier3Sim\Support;

interface Sleeper
{
    public function sleepMs(int $milliseconds): void;
}
