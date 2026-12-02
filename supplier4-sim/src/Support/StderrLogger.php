<?php

declare(strict_types=1);

namespace Supplier4Sim\Support;

final class StderrLogger implements Logger
{
    public function log(array $record): void
    {
        $stream = fopen('php://stderr', 'wb');
        if ($stream === false) {
            return;
        }

        fwrite($stream, Json::encode($record) . "\n");
        fclose($stream);
    }
}
