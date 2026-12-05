<?php

declare(strict_types=1);

namespace App\Services\Probing;

final readonly class ProbeTarget
{
    public function __construct(
        public string $host,
        public int $port,
        public string $address,
    ) {}

    /**
     * Pins the connection to the address that was checked, so the name cannot resolve to
     * something else between the check and the connection.
     *
     * @return array<int, list<string>>
     */
    public function curlOptions(): array
    {
        if (filter_var($this->host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        return [CURLOPT_RESOLVE => ["{$this->host}:{$this->port}:{$this->bracketedAddress()}"]];
    }

    public function socketAddress(): string
    {
        return "{$this->bracketedAddress()}:{$this->port}";
    }

    private function bracketedAddress(): string
    {
        return str_contains($this->address, ':') ? "[{$this->address}]" : $this->address;
    }
}
