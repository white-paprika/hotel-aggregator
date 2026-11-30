<?php

declare(strict_types=1);

namespace Supplier3Sim\Tests\Support;

use Supplier3Sim\Fixture\FixtureGenerator;
use Supplier3Sim\Http\Request;
use Supplier3Sim\Http\Response;
use Supplier3Sim\Kernel;
use Supplier3Sim\State\Store;
use Supplier3Sim\Support\FrozenClock;

final class Harness
{
    public function __construct(
        public readonly Kernel $kernel,
        public readonly FrozenClock $clock,
        public readonly Store $store,
        public readonly FixtureGenerator $fixtures,
        public readonly string $token = 'test-token',
    ) {
    }

    /**
     * @param array{headers?: array<string, string>, query?: array<string, mixed>, json?: array<string, mixed>|null, body?: string, auth?: bool} $options
     */
    public function call(string $method, string $path, array $options = []): Response
    {
        $headers = [];
        foreach ($options['headers'] ?? [] as $name => $value) {
            $headers[strtolower($name)] = $value;
        }
        if (($options['auth'] ?? true) === true) {
            $headers['authorization'] = 'Bearer ' . $this->token;
        }

        $body = $options['body'] ?? '';
        if (array_key_exists('json', $options) && $options['json'] !== null) {
            $body = json_encode($options['json'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $headers['content-type'] = 'application/json';
        }

        return $this->kernel->handle(Request::create(
            $method,
            $path,
            $headers,
            $options['query'] ?? [],
            $body,
        ));
    }
}
