<?php

declare(strict_types=1);

namespace Supplier1Sim\Support;

interface Logger
{
    /**
     * @param array<string, mixed> $record
     */
    public function log(array $record): void;
}
