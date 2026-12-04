<?php

declare(strict_types=1);

namespace App\Services\Probing;

use Illuminate\Support\Facades\Config;

/**
 * Decides whether a service URL may be probed, and at which address (STAT-62).
 *
 * Service URLs come from the database and are fetched from inside the shared production box,
 * so this is the SSRF boundary. Every address the host resolves to has to be public, unless
 * the exact host:port is on the allowlist for apps that really are local. Lifted from snag's
 * OutboundTarget.
 */
final class ProbeTargets
{
    /**
     * @var list<string>
     */
    private const NON_PUBLIC_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /**
     * Inside the global unicast block, the special-purpose ranges: IETF protocol assignments
     * (Teredo, benchmarking, ORCHID), documentation, and 6to4.
     *
     * @var list<string>
     */
    private const NON_PUBLIC_V6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    public function __construct(private readonly HostResolver $resolver) {}

    public function for(string $url): ProbeTarget
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw ProbeTargetRefused::malformed();
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $allowed = in_array("{$host}:{$port}", $this->allowlist(), true);
        $host = trim($host, '[]');

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : $this->resolver->resolve($host);

        if ($addresses === []) {
            throw ProbeTargetRefused::unresolvable();
        }

        foreach ($addresses as $address) {
            if (! $allowed && ! $this->isPublic($address)) {
                throw ProbeTargetRefused::privateAddress();
            }
        }

        return new ProbeTarget($host, $port, $addresses[0]);
    }

    /**
     * @return list<string>
     */
    private function allowlist(): array
    {
        $entries = array_filter(Config::array('services.monitor.allowed_private_targets', []), is_string(...));

        return array_values(array_map(fn (string $entry): string => strtolower($entry), $entries));
    }

    private function isPublic(string $address): bool
    {
        $packed = filter_var($address, FILTER_VALIDATE_IP) === false ? false : inet_pton($address);

        if ($packed === false) {
            return false;
        }

        $packed = $this->unwrap($packed);

        if (strlen($packed) === 4) {
            return ! $this->withinAny($packed, self::NON_PUBLIC_V4);
        }

        // Only 2000::/3 is global unicast. Everything else (loopback, link-local, unique-local,
        // multicast, NAT64 local-use, site-local) is refused without being listed.
        return $this->within($packed, '2000::/3') && ! $this->withinAny($packed, self::NON_PUBLIC_V6);
    }

    /**
     * @param  list<string>  $ranges
     */
    private function withinAny(string $packed, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if ($this->within($packed, $range)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An IPv4 address wearing an IPv6 costume (::ffff:a.b.c.d, or the NAT64 prefix) is checked as
     * the IPv4 address it is.
     */
    private function unwrap(string $packed): string
    {
        if (strlen($packed) !== 16) {
            return $packed;
        }

        $mapped = str_repeat("\0", 10)."\xff\xff";
        $nat64 = "\x00\x64\xff\x9b".str_repeat("\0", 8);

        if (str_starts_with($packed, $mapped) || str_starts_with($packed, $nat64)) {
            return substr($packed, 12);
        }

        return $packed;
    }

    private function within(string $packed, string $range): bool
    {
        [$base, $bits] = explode('/', $range);
        $packedBase = (string) inet_pton($base);

        $bytes = intdiv((int) $bits, 8);
        $remainder = (int) $bits % 8;

        if (substr($packed, 0, $bytes) !== substr($packedBase, 0, $bytes)) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($packedBase[$bytes]) & $mask);
    }
}
