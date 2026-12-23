<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Support;

use InvalidArgumentException;

class Regex
{
    /** @return list<string> */
    public function getHashtags(string $payload): array
    {
        throw_if(preg_match_all('/#[\p{L}\p{M}\p{N}_]+/u', $payload, $matches) === false, InvalidArgumentException::class, 'The payload must be valid UTF-8.');

        return $matches[0];
    }

    public function isEmail(string $payload, bool $uncommon = false): bool
    {
        return filter_var($payload, FILTER_VALIDATE_EMAIL, $uncommon ? FILTER_FLAG_EMAIL_UNICODE : 0) !== false;
    }

    public function isHexColor(string $payload): bool
    {
        return preg_match('/\A#(?:[a-fA-F0-9]{6}|[a-fA-F0-9]{3})\z/', $payload) === 1;
    }

    public function isIPv4Address(string $payload): bool
    {
        return filter_var($payload, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    public function isIPv6Address(string $payload): bool
    {
        return filter_var($payload, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    public function isIPAddress(string $payload): bool
    {
        return filter_var($payload, FILTER_VALIDATE_IP) !== false;
    }

    public function isLikePhpVariableChars(string $payload): bool
    {
        return preg_match('/\A[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\z/', $payload) === 1;
    }

    public function isSequenceOfUniqueChar(string $payload): bool
    {
        return preg_match('/\A(.)\1*\z/us', $payload) === 1;
    }

    public function isURL(string $payload): bool
    {
        if (filter_var($payload, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($payload);

        if ($parts === false || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https', 'ftp'], true) || isset($parts['user'])) {
            return false;
        }

        $host = $parts['host'] ?? '';

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return $this->isIPv6Address(substr($host, 1, -1));
        }

        if ($this->isIPv4Address($host)) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return false;
        }

        return ! str_contains($host, '.') || preg_match('/\.[a-z]{2,}\z/i', $host) === 1;
    }

    public function onlyAlpha(?string $payload, bool $allowSpace = false, bool $allowAccents = true): string
    {
        return $this->filterCharacters($payload, $allowSpace, $allowAccents, false);
    }

    public function onlyAlphaNumeric(?string $payload, bool $allowSpace = false, bool $allowAccents = true): string
    {
        return $this->filterCharacters($payload, $allowSpace, $allowAccents, true);
    }

    public function onlyNumeric(?string $payload, bool $allowSpace = false): string
    {
        return preg_replace($allowSpace ? '/[^0-9 ]/' : '/[^0-9]/', '', $payload ?? '') ?? '';
    }

    private function filterCharacters(?string $payload, bool $allowSpace, bool $allowAccents, bool $allowDigits): string
    {
        $allowed = $allowAccents ? '\p{L}\p{M}*' : '[a-zA-Z]';
        $allowed .= $allowSpace ? '| ' : '';
        $allowed .= $allowDigits ? '|[0-9]' : '';

        throw_if(preg_match_all('/'.$allowed.'/u', $payload ?? '', $matches) === false, InvalidArgumentException::class, 'The payload must be valid UTF-8.');

        return implode('', $matches[0]);
    }
}
