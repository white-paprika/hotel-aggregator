<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

final class NullLogger implements Logger
{
    public function log(array $record): void
    {
    }
}
