<?php

declare(strict_types=1);

namespace Supplier4Sim\Support;

final class NullLogger implements Logger
{
    public function log(array $record): void
    {
    }
}
