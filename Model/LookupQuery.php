<?php

namespace Kanboard\Plugin\Deed\Model;

use InvalidArgumentException;

final class LookupQuery
{
    /** @return array{0: string, 1: string} */
    public static function classify(string $query): array
    {
        if (filter_var($query, FILTER_VALIDATE_IP) !== false) {
            return ['network', $query];
        }

        if (preg_match('/\A(?:AS)?([0-9]+)\z/i', $query, $parts) && (int) $parts[1] <= 4294967295) {
            return ['autnum', 'AS'.(int) $parts[1]];
        }

        $domain = DomainModel::normalise($query);
        if (preg_match('/\.[0-9]+\z/', $domain)) {
            throw new InvalidArgumentException('invalid_domain');
        }

        return ['domain', $domain];
    }
}
