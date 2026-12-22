<?php

namespace Duplicator\Installer\Core\Deploy\Database;

use Duplicator\Installer\Core\Params\PrmMng;
use Duplicator\Installer\Utils\Log\Log;
use Duplicator\Libs\SearchReplace\SerializedData;
use VendorDuplicator\Amk\JsonSerialize\AbstractJsonSerializable;
use DUPX_ArchiveConfig;
use DUPX_DB_Functions;
use DUPX_DB_Tables;
use DUPX_DBInstall;
use Duplicator\Installer\Core\InstState;

class QueryFixes extends AbstractJsonSerializable
{
    const TEMP_POSTFIX                 = 't_';
    const USER_DEFINER_REPLACE_PATTERN = "/^(\s*(?:\/\*!\d+\s)?\s*(?:CREATE.+)?DEFINER\s*=)([^\*\s]+)(.*)$/m";
    const USER_DEFINER_REMOVE_PATTERN  = "/^(\s*(?:\/\*!\d+\s)?\s*(?:CREATE.+)?)(DEFINER\s*=\s*\S+)(.*)$/m";
    const USER_DEFINER_REMOVE_REPLACE  = '$1 $3';
    const SQL_SECURITY_INVOKER_PATTERN = "/^(\s*CREATE.+(?:PROCEDURE|FUNCTION)[\s\S]*)(BEGIN)([\s\S]*)$/";
    const SQL_SECURITY_INVOKER_REPLACE = "$1SQL SECURITY INVOKER\n$2$3";
    // Skips leading whitespace and comments; version-conditional comment openers count as code
    const LEADING_KEYWORD_PATTERN = '/^(?:\s+|(?:--|#)[^\n]*(?:\n|$)|\/\*!\d*|\/\*.*?\*\/)*+([a-z]+)/is';
    const SCHEMA_KEYWORDS         = [
        'CREATE',
        'ALTER',
        'SET',
    ];

    /** @var array{search: mixed[], replace: mixed[]} */
    protected $globalRules = [
        'search'  => [],
        'replace' => [],
    ];
    /** @var mixed[] */
    protected $tablesPrefixRules = [];
    /** @var string */
    protected $generatorLog = '';
    /** @var int max length in bytes of the serialized row values to rewrite, 0 for no limit */
    protected $maxSerializedLen = 0;

    /**
     * Class constructor
     */
    public function __construct()
    {
        $this->maxSerializedLen = (int) PrmMng::getInstance()->getValue(PrmMng::PARAM_MAX_SERIALIZE_CHECK) * 1000000;
        $this->rulesProcAndViews();
        $this->rulesMySQLEngine();
        $this->legacyCharsetAndCollation();
        $this->rulesTableNames();
    }

    /**
     * Filter props on json encode
     *
     * @return string[]
     */
    public function __sleep()
    {
        $props = array_keys(get_object_vars($this));
        return array_diff($props, ['generatorLog']);
    }

    /**
     * Write rules in log
     *
     * @return void
     */
    public function logRules(): void
    {
        if (strlen($this->generatorLog) == 0) {
            Log::info('NO GENERAL QUERY FIXES');
        } else {
            Log::info('QUERY FIXES');
            Log::info($this->generatorLog);
        }

        if (count($this->globalRules['search']) > 0) {
            Log::info('QUERY FIXES GLOBAL RULES');
            Log::incIndent();
            foreach ($this->globalRules['search'] as $index => $search) {
                Log::info('SEARCH  => ' . $search);
                Log::info('REPLACE => ' . $this->globalRules['replace'][$index] . "\n");
            }
            Log::resetIndent();
        }

        if (count($this->tablesPrefixRules) > 0) {
            Log::info('QUERY FIXES TABLES RULES');
            Log::incIndent();
            foreach ($this->tablesPrefixRules as $indexRulesSet => $ruleSet) {
                Log::info('RULESET ' . ($indexRulesSet + 1));
                Log::incIndent();
                foreach ($ruleSet['search'] as $index => $search) {
                    Log::info('SEARCH  => ' . $search);
                    Log::info('REPLACE => ' . $ruleSet['replace'][$index] . "\n");
                }
                Log::decIndent();
            }
            Log::resetIndent();
        }
    }

    /**
     * @param string $query query to fix
     *
     * @return string The query with appropriate substitutions done
     */
    public function applyFixes($query)
    {
        // Global rules rewrite schema clauses, on data statements they would rewrite stored values
        if (self::isSchemaQuery($query)) {
            $query = preg_replace($this->globalRules['search'], $this->globalRules['replace'], $query);
        }

        $query  = (string) $query;
        $insert = InsertQuery::split($query);
        if ($insert === null) {
            return (string) $this->applyTablesPrefixRules($query);
        }

        [
            $head,
            $values,
        ] = $insert;
        if (($head = $this->applyTablesPrefixRules($head)) === null) {
            return '';
        }
        if ($this->applyTablesPrefixRules($values) === $values) {
            return $head . $values;
        }

        // A rule applied to the whole text of the row values would change the length of the serialized ones
        $fixed = InsertQuery::replaceStrings(
            $values,
            fn(string $content): string => $this->fixStringLiteral($content, $head)
        ) ?? $this->applyTablesPrefixRules($values);

        return $fixed === null ? '' : $head . $fixed;
    }

    /**
     * Apply the table prefix rules to a text
     *
     * @param string $text text to rewrite
     *
     * @return ?string null when a rule fails
     */
    private function applyTablesPrefixRules(string $text): ?string
    {
        foreach ($this->tablesPrefixRules as $ruleSet) {
            $text = preg_replace($ruleSet['search'], $ruleSet['replace'], $text);
            if ($text === null) {
                return null;
            }
        }
        return $text;
    }

    /**
     * Apply the table prefix rules to a row value
     *
     * Plain text is rewritten as a whole. Serialized data is rewritten string by string, so its declared
     * lengths stay right and the rewrite can never turn text into a value of another type.
     *
     * @param string $content content of the string literal, escaped as it is in the query
     * @param string $head    head of the statement, for the log
     *
     * @return string
     */
    private function fixStringLiteral(string $content, string $head): string
    {
        $replaced = $this->applyTablesPrefixRules($content);
        if ($replaced === null || $replaced === $content) {
            return $content;
        }

        $value = InsertQuery::unescape($content);
        if (!SerializedData::isSerialized($value)) {
            return $replaced;
        }

        // Validating a value builds it in memory: too large a one could end the import with a fatal error
        $isTooLarge = $this->maxSerializedLen > 0 && strlen($value) > $this->maxSerializedLen;
        $fixed      = $isTooLarge ? $value : $this->fixString($value);
        if ($fixed === $value) {
            $this->logUntouchedValue($head);
            return $content;
        }
        return InsertQuery::escape($fixed);
    }

    /**
     * Apply the table prefix rules to the strings of valid serialized data, rewriting their lengths
     *
     * @param string $data serialized data
     *
     * @return ?string the data itself when it can't be rewritten, null when it is not valid serialized data
     */
    private function fixSerializedData(string $data): ?string
    {
        // Surrounding spaces are not part of the data: WordPress drops them before unserializing
        $serialized = trim($data);
        if (!SerializedData::isValid($serialized)) {
            return null;
        }

        $fixed = SerializedData::replaceStrings(
            $serialized,
            fn(string $text): string => $this->fixString($text)
        );
        if ($fixed === null || $fixed === $serialized) {
            return $data;
        }

        return substr_replace($data, $fixed, (int) strpos($data, $serialized), strlen($serialized));
    }

    /**
     * Apply the table prefix rules to an unescaped string: a row value or a string found inside serialized data
     *
     * @param string $text string value
     *
     * @return string
     */
    private function fixString(string $text): string
    {
        $replaced = $this->applyTablesPrefixRules($text);
        if ($replaced === null || $replaced === $text) {
            return $text;
        }
        if (!SerializedData::isSerialized($text)) {
            return $replaced;
        }

        $fixed = $this->fixSerializedData($text);
        if ($fixed !== null) {
            return $fixed;
        }
        // Broken at the source, it is rewritten as text unless that would make it valid
        return SerializedData::isValid(trim($replaced)) ? $text : $replaced;
    }

    /**
     * Log a serialized row value the table prefix rules matched and left as it is
     *
     * @param string $head head of the statement holding the value
     *
     * @return void
     */
    protected function logUntouchedValue(string $head): void
    {
        Log::info('QUERY FIXES: TABLE PREFIX NOT REPLACED IN A SERIALIZED VALUE OF [' . trim($head) . ']');
    }

    /**
     * Check whether the query is a schema or session statement the global rules may rewrite
     *
     * Data statements and unrecognized statements are never rewritten.
     *
     * @param string $query query to check
     *
     * @return bool
     */
    public static function isSchemaQuery(string $query): bool
    {
        if (preg_match(self::LEADING_KEYWORD_PATTERN, $query, $matches) !== 1) {
            return false;
        }
        return in_array(strtoupper($matches[1]), self::SCHEMA_KEYWORDS, true);
    }

    /**
     * Set search and replace rules
     *
     * @return void
     */
    protected function rulesProcAndViews()
    {
        if (InstState::isRestoreBackup()) {
            return;
        }

        $rules = self::procAndViewsRules(
            (bool) PrmMng::getInstance()->getValue(PrmMng::PARAM_DB_REMOVE_DEFINER),
            (string) PrmMng::getInstance()->getValue(PrmMng::PARAM_DB_USER),
            (string) PrmMng::getInstance()->getValue(PrmMng::PARAM_DB_HOST)
        );

        $this->globalRules['search']  = array_merge($this->globalRules['search'], $rules['search']);
        $this->globalRules['replace'] = array_merge($this->globalRules['replace'], $rules['replace']);

        $this->generatorLog .= "GLOBAL RULES ADDED: PROC AND VIEWS\n";
    }

    /**
     * Build the rules giving procedures, functions, triggers and views a definer of the destination server
     *
     * @param bool   $removeDefiner true to remove the definer, false to replace it with the database user
     * @param string $dbUser        database user of the destination
     * @param string $dbHost        database host of the destination
     *
     * @return array{search: string[], replace: string[]}
     */
    public static function procAndViewsRules(bool $removeDefiner, string $dbUser, string $dbHost): array
    {
        $rules = [
            'search'  => [],
            'replace' => [],
        ];

        if ($removeDefiner) {
            $rules['search'][]  = self::USER_DEFINER_REMOVE_PATTERN;
            $rules['replace'][] = self::USER_DEFINER_REMOVE_REPLACE;
        } else {
            $definerHost = (($dbHost == "localhost" || $dbHost == "127.0.0.1") ? $dbHost : '%');

            $rules['search'][]  = self::USER_DEFINER_REPLACE_PATTERN;
            $rules['replace'][] = '$1' . addcslashes("`" . $dbUser . "`@`" . $definerHost . "`", '\\$') . '$3';
        }

        $rules['search'][]  = self::SQL_SECURITY_INVOKER_PATTERN;
        $rules['replace'][] = self::SQL_SECURITY_INVOKER_REPLACE;

        return $rules;
    }

    /**
     * Check invalid SQL engines
     *
     * @return void
     */
    protected function rulesMySQLEngine()
    {
        $invalidEngines = DUPX_ArchiveConfig::getInstance()->invalidEngines();

        if (empty($invalidEngines)) {
            return;
        }

        $rules = self::engineRules($invalidEngines, (string) DUPX_DB_Functions::getInstance()->getDefaultEngine());

        $this->globalRules['search']  = array_merge($this->globalRules['search'], $rules['search']);
        $this->globalRules['replace'] = array_merge($this->globalRules['replace'], $rules['replace']);

        $this->generatorLog .= "GLOBAL RULES ADDED: MYSQL ENGINES\n";
    }

    /**
     * Build the rule replacing the storage engines missing on the destination with the default one
     *
     * @param string[] $invalidEngines storage engines missing on the destination
     * @param string   $defaultEngine  replacement storage engine
     *
     * @return array{search: string[], replace: string[]}
     */
    public static function engineRules(array $invalidEngines, string $defaultEngine): array
    {
        $invalidEngines = array_map(fn($engine): string => preg_quote($engine, '/'), $invalidEngines);

        return [
            'search'  => ['/^(\s*(?:\/\*!\d+\s)?\s*CREATE.+ENGINE=)(' . implode('|', $invalidEngines) . ')(.*)$/ms'],
            'replace' => ['$1' . $defaultEngine . '$3'],
        ];
    }

    /**
     * Set legacy charset adn collation rules
     *
     * Regex managed examples
     *  - `meta_value` longtext CHARACTER SET utf16 COLLATE utf16_slovak_ci DEFAULT NULL,
     *  - `comment_author` tinytext COLLATE utf8mb4_unicode_ci NOT NULL,
     *  - ) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci_test;
     *  - ) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4;
     *
     * accept ['"`]charset['"`]
     *
     * @return void
     */
    public function legacyCharsetAndCollation(): void
    {
        $invalidCharsets   = DUPX_ArchiveConfig::getInstance()->invalidCharsets();
        $invalidCollations = DUPX_ArchiveConfig::getInstance()->invalidCollations();

        $rules = self::charsetAndCollationRules(
            $invalidCharsets,
            $invalidCollations,
            DUPX_DB_Functions::getInstance()->getRealCharsetByParam(),
            DUPX_DB_Functions::getInstance()->getRealCollateByParam()
        );

        $this->globalRules['search']  = array_merge($this->globalRules['search'], $rules['search']);
        $this->globalRules['replace'] = array_merge($this->globalRules['replace'], $rules['replace']);

        if (count($invalidCharsets) > 0) {
            $this->generatorLog .= "GLOBAL RULES ADDED: INVALID CHARSETS\n";
        }
        if (count($invalidCollations) > 0) {
            $this->generatorLog .= "GLOBAL RULES ADDED: INVALID COLLATIONS\n";
        }
    }

    /**
     * Build the rules replacing invalid charsets and collations with the default ones
     *
     * Captured names exclude the backslash, so an escape byte of a string literal is never replaced.
     *
     * @param string[] $invalidCharsets   charsets missing on the destination
     * @param string[] $invalidCollations collations missing on the destination
     * @param string   $defCharset        replacement charset
     * @param string   $defCollate        replacement collation
     *
     * @return array{search: string[], replace: string[]}
     */
    public static function charsetAndCollationRules(
        array $invalidCharsets,
        array $invalidCollations,
        string $defCharset,
        string $defCollate
    ): array {
        $rules = [
            'search'  => [],
            'replace' => [],
        ];

        $defCharsetRegex = addcslashes($defCharset, '\\$');
        $defCollateRegex = addcslashes($defCollate, '\\$');

        if (count($invalidCharsets) > 0) {
            $invalidChrRegex = '(?:' . implode('|', array_map(fn($val): string => preg_quote($val, '/'), $invalidCharsets)) . ')';

            $rules['search'][]  = '/(^.*(?:CHARSET|CHARACTER SET)\s*[\s=]\s*[`\'"]?)(' .
                $invalidChrRegex . ')([`\'"]?\s.*COLLATE\s*[\s=]\s*[`\'"]?)([^`\'"\s;,\\\\]+)([`\'"]?.*$)/m';
            $rules['replace'][] = '$1' . $defCharsetRegex . '$3' . $defCollateRegex . '$5';
            $rules['search'][]  = '/(^.*COLLATE\s*[\s=]\s*[`\'"]?)([^`\'"\s;,\\\\]+)([`\'"]?\s.*(?:CHARSET|CHARACTER SET)\s*[\s=]\s*[`\'"]?)(' .
                $invalidChrRegex . ')([`\'"]?[\s;,].*$)/m';
            $rules['replace'][] = '$1' . $defCollateRegex . '$3' . $defCharsetRegex . '$5';
            $rules['search'][]  = '/(^.*(?:CHARSET|CHARACTER SET)\s*[\s=]\s*[`\'"]?)(' . $invalidChrRegex . ')([`\'"]?[\s;,].*$)/m';
            $rules['replace'][] = '$1' . $defCharsetRegex . '$3';
        }

        if (count($invalidCollations) > 0) {
            $invalidColRegex = '(?:' . implode('|', array_map(fn($val): string => preg_quote($val, '/'), $invalidCollations)) . ')';

            $rules['search'][]  = '/(^.*(?:CHARSET|CHARACTER SET)\s*[\s=]\s*[`\'"]?)([^`\'"\s;,\\\\]+)([`\'"]?\s.*COLLATE\s*[\s=]\s*[`\'"]?)(' .
                $invalidColRegex . ')([`\'"]?[\s;,].*$)/m';
            $rules['replace'][] = '$1' . $defCharsetRegex . '$3' . $defCollateRegex . '$5';
            $rules['search'][]  = '/(^.*COLLATE\s*[\s=]\s*[`\'"]?)(' .
                $invalidColRegex . ')([`\'"]?\s.*(?:CHARSET|CHARACTER SET)\s*[\s=]\s*[`\'"]?)([^`\'"\s;,\\\\]+)([`\'"]?.*$)/m';
            $rules['replace'][] = '$1' . $defCollateRegex . '$3' . $defCharsetRegex . '$5';
            $rules['search'][]  = '/(^.*COLLATE\s*[\s=]\s*[`\'"]?)(' . $invalidColRegex . ')([`\'"]?[\s;,].*$)/m';
            $rules['replace'][] = '$1' . $defCollateRegex . '$3';
        }

        return $rules;
    }

    /**
     * Set search and replace table prefix rules
     *
     * @return void
     */
    protected function rulesTableNames()
    {
        $this->tablesPrefixRules = self::tablePrefixRules(
            DUPX_DB_Tables::getInstance()->getRenameTablesMapping(),
            DUPX_DBInstall::TABLES_REGEX_CHUNK_SIZE,
            $this->generatorLog
        );
    }

    /**
     * Build the rules renaming the tables of a prefix mapping
     *
     * Prefixes that are both a source and a destination go through a temporary prefix, removed by the last rules set.
     *
     * @param array<string, array<string, string[]>> $mapping   table names without prefix, by old prefix and new prefix
     * @param int                                    $chunkSize max table names joined in a single regex
     * @param string                                 $log       receives the description of the rules
     *
     * @return array<int, array{search: string[], replace: string[]}>
     */
    public static function tablePrefixRules(array $mapping, int $chunkSize, string &$log = ''): array
    {
        $rules = [];

        $oldPrefixes = array_keys($mapping);
        $newPrefixes = [];
        foreach ($mapping as $oldPrefix => $newMapping) {
            $newPrefixes = array_merge($newPrefixes, array_keys($newMapping));
        }
        $newPrefixes = array_unique($newPrefixes);

        // Prevent double transformation with temp prefix
        $doublePrefixes = array_intersect($oldPrefixes, $newPrefixes);
        if (count($doublePrefixes) > 0) {
            $log .= 'DOUBLE PREFIXES ' . Log::v2str($doublePrefixes);
        }

        foreach ($mapping as $oldPrefix => $newMapping) {
            $rulesSet = [
                'search'  => [],
                'replace' => [],
            ];

            $quoteOldPrefix = preg_quote($oldPrefix, '/');

            foreach ($newMapping as $newPrefix => $commons) {
                $log .= "TABLES RULES ADDED: CHANGE TABLES PREFIX " . $oldPrefix . " TO " . $newPrefix ;
                if (in_array($newPrefix, $doublePrefixes)) {
                    $log       .= " [USE TMP PREFIX]\n";
                    $newPrefix .= self::TEMP_POSTFIX;
                } else {
                    $log .= "\n";
                }
                $log .= "\tFOR TABLES " . implode(',', $commons) . "\n";

                $quoteNewPrefix = addcslashes($newPrefix, '\\$');
                $quoteCommons   = array_map(
                    fn($val): string => preg_quote($val, '/'),
                    $commons
                );

                for ($i = 0; $i < ceil(count($quoteCommons) / $chunkSize); $i++) {
                    $subArray = array_slice($quoteCommons, $i * $chunkSize, $chunkSize);

                    if (count($subArray) == 0) {
                        break;
                    }

                    $rulesSet['search'][]  = '/' . $quoteOldPrefix . '(' . implode('|', $subArray) . ')/m';
                    $rulesSet['replace'][] = $quoteNewPrefix . '$1';
                }

                $rulesSet['search'][]  = '/(CONSTRAINT[\s\t]+[`\'"]?.+)(?-i)' . $quoteOldPrefix . '(?i)(.+[`\'"]?[\s\t]+FOREIGN[\s\t]+KEY)/mi';
                $rulesSet['replace'][] = '$1' . $quoteNewPrefix . '$2';
            }

            if (count($rulesSet['search']) > 0) {
                $rules[] = $rulesSet;
            }
        }

        if (count($doublePrefixes)) {
            // REMOVE TEMP PREFIXES
            $rulesSet = [
                'search'  => [],
                'replace' => [],
            ];

            foreach ($doublePrefixes as $prefix) {
                $quoteTempPrefix = preg_quote($prefix . self::TEMP_POSTFIX, '/');
                $quotePrefix     = addcslashes($prefix, '\\$');

                $rulesSet['search'][]  = '/' . $quoteTempPrefix . '/m';
                $rulesSet['replace'][] = $quotePrefix . '$1';
            }

            $rules[] = $rulesSet;
        }

        return $rules;
    }
}
