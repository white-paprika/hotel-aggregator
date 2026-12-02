<?php

declare(strict_types=1);

use Supplier4Sim\Http\Request;
use Supplier4Sim\Kernel;
use Supplier4Sim\Support\Json;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $kernel = Kernel::fromEnvironment();
} catch (Throwable $error) {
    $record = Json::encode([
        'request_id' => '',
        'endpoint' => 'boot',
        'supplier_id' => 'supplier4',
        'outcome' => 'boot_failed',
        'message' => $error->getMessage(),
    ]);
    $stderr = fopen('php://stderr', 'wb');
    if ($stderr !== false) {
        fwrite($stderr, $record . "\n");
        fclose($stderr);
    }
    exit(1);
}

$handle = static function () use ($kernel): void {
    $kernel->handle(Request::fromGlobals())->send();
};

if (function_exists('frankenphp_handle_request')) {
    do {
        $keepRunning = frankenphp_handle_request($handle);
        gc_collect_cycles();
    } while ($keepRunning);

    return;
}

$handle();
