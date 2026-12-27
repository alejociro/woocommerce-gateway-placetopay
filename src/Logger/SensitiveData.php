<?php

namespace PlacetoPay\PaymentMethod\Logger;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Masks the authentication data and secrets before they are written to the logs or shown in the admin page.
 *
 * The library logs every request with its authentication (login, tranKey digest, nonce) when the debug is
 * enabled, and the logs are shown in the admin page and downloaded to send them to support.
 */
class SensitiveData
{
    const MASK = '****';

    /**
     * Keys whose value is hidden.
     */
    const SECRET_KEYS = ['tranKey', 'nonce', 'password', 'cvv', 'token', 'subtoken'];

    /**
     * Keys whose value is shown only with its first characters, so the merchant can tell which one it is.
     */
    const PARTIAL_KEYS = ['login'];

    const VISIBLE_CHARACTERS = 4;

    public static function mask(array $data): array
    {
        // The token of a saved card comes as a list of keyword and value pairs (instrument of the subscription).
        if (isset($data['keyword'], $data['value']) && in_array($data['keyword'], self::SECRET_KEYS, true) && is_scalar($data['value'])) {
            $data['value'] = self::MASK;
        }

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::SECRET_KEYS, true) && is_scalar($value)) {
                $data[$key] = self::MASK;
            } elseif (is_string($key) && in_array($key, self::PARTIAL_KEYS, true) && is_scalar($value)) {
                $data[$key] = self::partial((string) $value);
            } elseif (is_array($value)) {
                $data[$key] = self::mask($value);
            } elseif (is_string($value) && self::looksLikeJson($value)) {
                // The responses are logged as the JSON text received.
                $decoded = json_decode($value, true);
                $data[$key] = is_array($decoded) ? json_encode(self::mask($decoded), JSON_UNESCAPED_UNICODE) : $value;
            }
        }

        return $data;
    }

    /**
     * Masks the values in a text already logged, for the logs written before the masking existed.
     * Handles `"key":"value"` and the escaped `\"key\":\"value\"` of a JSON inside a JSON.
     */
    public static function maskText(string $text): string
    {
        $keys = implode('|', array_merge(self::SECRET_KEYS, self::PARTIAL_KEYS));
        $secretKeys = implode('|', self::SECRET_KEYS);

        // Keyword and value pairs: "keyword":"token","value":"...".
        $text = (string) preg_replace(
            '/((?:\\\\)?"keyword(?:\\\\)?"\s*:\s*(?:\\\\)?"(?:' . $secretKeys . ')(?:\\\\)?"\s*,\s*(?:\\\\)?"value(?:\\\\)?"\s*:\s*(?:\\\\)?")((?:[^"\\\\]|\\\\\/)*)/',
            '${1}' . self::MASK,
            $text
        );

        return (string) preg_replace_callback(
            '/((?:\\\\)?"(' . $keys . ')(?:\\\\)?"\s*:\s*(?:\\\\)?")((?:[^"\\\\]|\\\\\/)*)/',
            function (array $matches) {
                $value = in_array($matches[2], self::PARTIAL_KEYS, true) ? self::partial($matches[3]) : self::MASK;

                return $matches[1] . $value;
            },
            $text
        );
    }

    private static function partial(string $value): string
    {
        return strlen($value) > self::VISIBLE_CHARACTERS
            ? substr($value, 0, self::VISIBLE_CHARACTERS) . self::MASK
            : self::MASK;
    }

    private static function looksLikeJson(string $value): bool
    {
        $value = ltrim($value);

        return $value !== '' && ($value[0] === '{' || $value[0] === '[');
    }
}
