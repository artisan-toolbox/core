<?php

declare(strict_types=1);

use ArtisanToolbox\Core\Facades\Regex;
use ArtisanToolbox\Core\Support\Regex as RegexSupport;

it('resolves the regex service through the facade and container', function () {
    expect(Regex::getFacadeRoot())->toBe(resolve(RegexSupport::class))
        ->and(Regex::getHashtags('Save #café #laravel #café and #'))->toBe(['#café', '#laravel', '#café'])
        ->and(Regex::getHashtags('no tags'))->toBe([]);
});

it('validates ordinary and uncommon emails', function () {
    expect(Regex::isEmail('a+b@test-mail.example'))->toBeTrue()
        ->and(Regex::isEmail('joão@example.com'))->toBeFalse()
        ->and(Regex::isEmail('joão@example.com', uncommon: true))->toBeTrue()
        ->and(Regex::isEmail('a..b@example.com'))->toBeFalse()
        ->and(Regex::isEmail('a@example'))->toBeFalse();
});

it('validates hexadecimal colors and complete PHP variable identifiers', function () {
    expect(Regex::isHexColor('#abc'))->toBeTrue()
        ->and(Regex::isHexColor('#123abc'))->toBeTrue()
        ->and(Regex::isHexColor("#abc\n"))->toBeFalse()
        ->and(Regex::isHexColor('#abcd'))->toBeFalse()
        ->and(Regex::isLikePhpVariableChars('á_name1'))->toBeTrue()
        ->and(Regex::isLikePhpVariableChars('1name'))->toBeFalse()
        ->and(Regex::isLikePhpVariableChars("name\n"))->toBeFalse();
});

it('validates IPv4 and IPv6 addresses with their native syntax', function () {
    expect(Regex::isIPv4Address('127.0.0.1'))->toBeTrue()
        ->and(Regex::isIPv4Address('256.0.0.1'))->toBeFalse()
        ->and(Regex::isIPv4Address('127.00.0.1'))->toBeFalse()
        ->and(Regex::isIPv6Address('::ffff:192.168.1.1'))->toBeTrue()
        ->and(Regex::isIPv6Address('2001:db8:::1'))->toBeFalse()
        ->and(Regex::isIPAddress('::1'))->toBeTrue()
        ->and(Regex::isIPAddress('10.0.0.1'))->toBeTrue()
        ->and(Regex::isIPAddress('abc'))->toBeFalse();
});

it('detects nonempty strings consisting of a repeated Unicode character', function () {
    expect(Regex::isSequenceOfUniqueChar('aaaa'))->toBeTrue()
        ->and(Regex::isSequenceOfUniqueChar('ééé'))->toBeTrue()
        ->and(Regex::isSequenceOfUniqueChar('a'))->toBeTrue()
        ->and(Regex::isSequenceOfUniqueChar('éè'))->toBeFalse()
        ->and(Regex::isSequenceOfUniqueChar(''))->toBeFalse();
});

it('validates URLs with the supported protocols, local hosts and IP literals', function () {
    foreach (['https://example.com?query=1', 'http://localhost:8080', 'https://127.0.0.1/path', 'http://[::1]', 'ftp://ftp.example.com/file.txt'] as $url) {
        expect(Regex::isURL($url))->toBeTrue();
    }

    foreach (['https://example.c', 'http://invalid..com', 'ftp://invalid..com', 'ftp://-bad.com', 'ftp://[zz]', 'ftp://example.c', 'http://example.com:99999', 'https://user:password@example.com', 'https://user@example.com', 'https://example.com/path with spaces', 'gopher://example.com', '//example.com'] as $url) {
        expect(Regex::isURL($url))->toBeFalse();
    }
});

it('filters Unicode letters, ASCII digits and optional spaces', function () {
    expect(Regex::onlyAlpha('A1ã2×3É4_Ł'))->toBe('AãÉŁ')
        ->and(Regex::onlyAlpha('A1ã2×3É4_Ł', allowAccents: false))->toBe('A')
        ->and(Regex::onlyAlpha("e\u{0301}"))->toBe("e\u{0301}")
        ->and(Regex::onlyAlpha('⚠️'))->toBe('')
        ->and(Regex::onlyAlphaNumeric("2\u{0301}"))->toBe('2')
        ->and(Regex::onlyAlphaNumeric('a ã÷12١', allowSpace: true))->toBe('a ã12')
        ->and(Regex::onlyAlphaNumeric('a ã÷12١', allowAccents: false))->toBe('a12')
        ->and(Regex::onlyNumeric(' 1a2b٣ ', allowSpace: true))->toBe(' 12 ')
        ->and(Regex::onlyNumeric(' 1a2b٣ '))->toBe('12')
        ->and(Regex::onlyAlpha(null))->toBe('')
        ->and(Regex::onlyAlphaNumeric(null))->toBe('')
        ->and(Regex::onlyNumeric(null))->toBe('');
});

it('rejects malformed UTF-8 in Unicode extraction and filtering', function () {
    expect(fn () => Regex::getHashtags("\xff"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Regex::onlyAlpha("\xff"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Regex::onlyAlphaNumeric("\xff"))->toThrow(InvalidArgumentException::class);
});
