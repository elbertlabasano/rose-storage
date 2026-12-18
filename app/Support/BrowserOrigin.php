<?php

namespace App\Support;

class BrowserOrigin
{
    public static function normalize(string $value): ?string
    {
        // Origins have no credentials, path, query, fragment, or wildcards.
        if (! preg_match('~\Ahttps?://[^/?#\s@\\\\]+/?\z~iD', $value)) {
            return null;
        }
        $parts = parse_url($value);
        if ($parts === false || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $address = trim($host, '[]');
        if (! filter_var($address, FILTER_VALIDATE_IP)
            && ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return null;
        }

        return $scheme.'://'.$host.(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80) ? '' : ':'.$port);
    }
}
