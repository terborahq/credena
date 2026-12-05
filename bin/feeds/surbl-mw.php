<?php

use App\Monitoring\CompleteDomainFeed;
use App\Monitoring\DnsResolver;
use App\Monitoring\FeedAccessDenied;
use App\Monitoring\Sighting;

return new class implements CompleteDomainFeed {
    private ?DnsResolver $dns = null;

    public function name(): string
    {
        return 'SURBL Malware (MW)';
    }

    public function reference(): string
    {
        return 'https://www.surbl.org/lists#mw';
    }

    public function configuration(): string
    {
        return 'Use a SURBL-authorized Multi zone and DNS resolver, or a licensed local mirror. MW provides domain-level evidence.';
    }

    public function ready(): bool
    {
        $zone = $this->zone();
        return str_contains($zone, '.') && filter_var($zone, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && !filter_var($zone, FILTER_VALIDATE_IP) && filter_var(envi('SURBL_MW_RESOLVER', ''), FILTER_VALIDATE_IP)
            && filter_var(envi('SURBL_MW_PORT', '53'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    }

    public function check(string $domain): array
    {
        $query = $domain . '.' . $this->zone();
        if (strlen($query) > 253) {
            throw new RuntimeException('Domain is too long for the configured lookup zone.');
        }
        $this->dns ??= new DnsResolver(envi('SURBL_MW_RESOLVER'), (int) envi('SURBL_MW_PORT', '53'));
        $addresses = $this->dns->addresses($query);
        foreach ($addresses as $address) {
            if ($address === '127.0.0.1') {
                throw new FeedAccessDenied('SURBL rejected access. Check the service agreement and resolver configuration.');
            }
            [$network, , , $flags] = array_map('intval', explode('.', $address));
            if ($network !== 127 || ($flags & 0b11) !== 0 || $flags === 0) {
                throw new RuntimeException('Unexpected SURBL response.');
            }
        }
        foreach ($addresses as $address) {
            if (((int) substr($address, strrpos($address, '.') + 1) & 16) !== 0) {
                return [new Sighting('malware', note: "SURBL MW matched $domain. DNS A response: $address.")];
            }
        }
        return [];
    }

    private function zone(): string
    {
        return strtolower(rtrim(envi('SURBL_MW_ZONE', ''), '.'));
    }
};
