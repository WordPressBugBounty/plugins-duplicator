<?php

declare(strict_types=1);

namespace Duplicator\Installer\Core\Deploy\Database;

/**
 * Reads an INSERT statement of a dump: the head naming the table, the row values and their string literals
 */
final class InsertQuery
{
    // Leading comments and the statement up to the VALUES keyword: no row value comes before it
    private const HEAD_PATTERN = '/^(?:\s+|(?:--|#)[^\n]*(?:\n|$)|\/\*!\d*|\/\*.*?\*\/)*+INSERT\s+(?:IGNORE\s+)?INTO\s+' .
        '(?:`[^`]+`|"[^"]+"|[^\s`"\'(]+)\s*(?:\((?:[^)\'"]|"[^"]*")*\)\s*)?VALUES\b/is';

    private const ESCAPES = [
        "\0"   => '\\0',
        "\n"   => '\\n',
        "\r"   => '\\r',
        '\\'   => '\\\\',
        "'"    => "\\'",
        '"'    => '\\"',
        "\x1a" => '\\Z',
    ];

    // The wildcard escapes keep their backslash outside a pattern, any char not listed loses it
    private const UNESCAPES = [
        '0' => "\0",
        'b' => "\x08",
        'n' => "\n",
        'r' => "\r",
        't' => "\t",
        'Z' => "\x1a",
        '%' => '\\%',
        '_' => '\\_',
    ];

    /**
     * Class constructor
     */
    private function __construct()
    {
    }

    /**
     * Splits an INSERT statement into its head, up to the VALUES keyword, and its row values
     *
     * @param string $query Query to split
     *
     * @return ?array{0: string, 1: string} null when the query is not an INSERT statement with a list of values
     */
    public static function split(string $query): ?array
    {
        $matches = [];
        if (preg_match(self::HEAD_PATTERN, $query, $matches) !== 1) {
            return null;
        }

        return [
            $matches[0],
            (string) substr($query, strlen($matches[0])),
        ];
    }

    /**
     * Replaces the content of every string literal of the row values, leaving any other byte as it is
     *
     * @param string                  $values  Row values of an INSERT statement
     * @param callable(string):string $replace Receives the content of a literal, escaped as it is in the query, and returns the new one
     *
     * @return ?string null when a string literal is not closed
     */
    public static function replaceStrings(string $values, callable $replace): ?string
    {
        $result = '';
        $offset = 0;
        $length = strlen($values);

        while ($offset < $length) {
            $skip    = strcspn($values, '\'"', $offset);
            $result .= substr($values, $offset, $skip);
            $offset += $skip;
            if ($offset >= $length) {
                break;
            }

            $quote = $values[$offset];
            $end   = $offset + 1;
            while ($end < $length) {
                $end += strcspn($values, $quote . '\\', $end);
                if ($end >= $length || $values[$end] === $quote) {
                    break;
                }
                // The escaped byte never closes the literal
                $end += 2;
            }
            if ($end >= $length) {
                return null;
            }

            $result .= $quote . $replace((string) substr($values, $offset + 1, $end - $offset - 1)) . $quote;
            $offset  = $end + 1;
        }

        return $result;
    }

    /**
     * Returns the value a string literal holds
     *
     * @param string $content Content of a string literal, escaped as it is in the query
     *
     * @return string
     */
    public static function unescape(string $content): string
    {
        if (strpos($content, '\\') === false) {
            return $content;
        }

        $result = preg_replace_callback(
            '/\\\\(.)/s',
            static fn(array $matches): string => self::UNESCAPES[$matches[1]] ?? $matches[1],
            $content
        );

        return $result ?? $content;
    }

    /**
     * Escapes a value as the content of a string literal, for either quote
     *
     * @param string $value Value to escape
     *
     * @return string
     */
    public static function escape(string $value): string
    {
        return strtr($value, self::ESCAPES);
    }
}
