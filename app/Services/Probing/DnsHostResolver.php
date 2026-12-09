<?php

declare(strict_types=1);

namespace App\Services\Probing;

final class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $addresses = array_merge(
            gethostbynamel($host) ?: [],
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );

        return array_values(array_unique(array_filter($addresses, is_string(...))));
    }
}
