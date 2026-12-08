<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter\Support;

/**
 * Extracts the exact source text of the elements of a top-level array value
 * from a JSON object document — the piece `json_decode` cannot give back:
 * once a page is decoded, the per-record wire text is gone.
 *
 * The S3 scroll page delivers `{"hotels":[...], "next_cursor":...}`; the
 * adapter slices `hotels` so each record's rawBody IS the verbatim text the
 * supplier sent (whitespace, key order and all), and rawPayload is decoded
 * FROM that slice — body → decode, never re-encode.
 *
 * Deliberately small: string/escape/depth-aware scanning only. The caller
 * validates the document first (json_decode) and pairs slices with decoded
 * records positionally; a count mismatch is the caller's loud failure.
 */
final class JsonArraySlicer
{
    /**
     * @return list<string>
     */
    public static function elements(string $json, string $key): array
    {
        $valueStart = self::topLevelValueStart($json, $key);
        if ($valueStart === null) {
            return [];
        }

        $openBracket = self::skipWhitespace($json, $valueStart);
        if (($json[$openBracket] ?? '') !== '[') {
            return [];
        }

        return self::arrayElements($json, $openBracket);
    }

    /**
     * Position just after the `:` of the first top-level `"<key>"` token.
     */
    private static function topLevelValueStart(string $json, string $key): ?int
    {
        $depth = 0;
        $i = 0;
        $length = strlen($json);

        while ($i < $length) {
            $char = $json[$i];

            if ($char === '"') {
                [$closingQuote, $raw] = self::scanString($json, $i);

                // depth 1 = a key of the root object (the page shape
                // {"hotels":[...], ...}); deeper keys never match
                if ($depth === 1 && $raw === $key) {
                    $colon = self::skipWhitespace($json, $closingQuote + 1);

                    if (($json[$colon] ?? '') === ':') {
                        return $colon + 1;
                    }
                }

                $i = $closingQuote + 1;
                continue;
            }

            if ($char === '{' || $char === '[') {
                ++$depth;
            } elseif ($char === '}' || $char === ']') {
                $depth = max(0, $depth - 1);
            }

            ++$i;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function arrayElements(string $json, int $openBracket): array
    {
        $elements = [];
        $length = strlen($json);
        $i = self::skipWhitespace($json, $openBracket + 1);

        while ($i < $length) {
            if ($json[$i] === ']') {
                break;
            }

            $end = self::scanValue($json, $i);
            if ($end === null) {
                break; // truncated mid-element — the caller's count check reports it
            }

            $elements[] = substr($json, $i, $end - $i);

            $i = self::skipWhitespace($json, $end);

            if (($json[$i] ?? '') === ',') {
                $i = self::skipWhitespace($json, $i + 1);
                continue;
            }

            break; // ']' or anything unexpected
        }

        return $elements;
    }

    /**
     * Index just after the value starting at $start; null when the document
     * ends mid-value.
     */
    private static function scanValue(string $json, int $start): ?int
    {
        $length = strlen($json);
        $char = $json[$start] ?? '';

        if ($char === '{' || $char === '[') {
            $depth = 0;
            $i = $start;

            while ($i < $length) {
                $current = $json[$i];

                if ($current === '"') {
                    $i = self::scanString($json, $i)[0] + 1;
                    continue;
                }

                if ($current === '{' || $current === '[') {
                    ++$depth;
                } elseif ($current === '}' || $current === ']') {
                    --$depth;

                    if ($depth === 0) {
                        return $i + 1;
                    }
                }

                ++$i;
            }

            return null;
        }

        if ($char === '"') {
            return self::scanString($json, $start)[0] + 1;
        }

        $i = $start;
        while ($i < $length && $json[$i] !== ',' && $json[$i] !== ']') {
            ++$i;
        }

        return $i;
    }

    /**
     * @return array{int, string} [index of the closing quote, inner raw text]
     */
    private static function scanString(string $json, int $openQuote): array
    {
        $i = $openQuote + 1;
        $length = strlen($json);

        while ($i < $length) {
            $char = $json[$i];

            if ($char === '\\') {
                $i += 2;
                continue;
            }

            if ($char === '"') {
                return [$i, substr($json, $openQuote + 1, $i - $openQuote - 1)];
            }

            ++$i;
        }

        return [$length - 1, substr($json, $openQuote + 1)];
    }

    private static function skipWhitespace(string $json, int $position): int
    {
        $length = strlen($json);

        while ($position < $length) {
            $char = $json[$position];

            if ($char !== ' ' && $char !== "\t" && $char !== "\n" && $char !== "\r") {
                break;
            }

            ++$position;
        }

        return $position;
    }
}
