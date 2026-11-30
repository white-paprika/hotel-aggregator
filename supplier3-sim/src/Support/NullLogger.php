<?php

declare(strict_types=1);

namespace Supplier3Sim\Support;

final class NullLogger implements Logger
{
    public function log(array $record): void
    {
    }
}
