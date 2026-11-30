<?php

declare(strict_types=1);

namespace unit\modules\support;

/**
 * Journal settings written by the code under test: the rows of the
 * "INSERT INTO REVIEW_SETTING (RVID, SETTING, VALUE) VALUES ..." statements recorded by the adapter.
 */
final class WrittenReviewSettings
{
    private const VALUE = "'(?:[^'\\\\]|\\\\.)*'|-?[0-9.]+";

    private function __construct()
    {
    }

    /**
     * @return array<string, string> setting => written value, the last write of a setting winning
     */
    public static function from(RecordingDbAdapter $db): array
    {
        $settings = [];
        $row = '/\((\d+),(' . self::VALUE . '),(' . self::VALUE . ')\)/';

        foreach (array_column($db->queries(), 'sql') as $sql) {
            if (!str_starts_with($sql, 'INSERT INTO ' . T_REVIEW_SETTINGS . ' ')) {
                continue;
            }

            preg_match_all($row, $sql, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $settings[self::unquote($match[2])] = self::unquote($match[3]);
            }
        }

        return $settings;
    }

    private static function unquote(string $value): string
    {
        return str_starts_with($value, "'") ? stripcslashes(substr($value, 1, -1)) : $value;
    }
}
