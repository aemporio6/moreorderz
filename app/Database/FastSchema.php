<?php

namespace App\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\MariaDbBuilder;

/**
 * Audit 24-12 (speed): "does this table / column exist?" is asked in many places – Merges asked it 1,405 times for one screen, each time a query on the server.
 * In a web request the answer is read once: the tables in one query, the columns table by table, and all of them together when a screen asks about many.
 * Commands and tests keep Laravel's own (a migration changes tables while it runs). A change made through Schema forgets everything.
 */
class FastSchema extends MariaDbBuilder
{
    private const ALL_AFTER = 5;
    private static array $tables = [];
    private static array $cols = [];
    private static array $asked = [];

    public static function forget(): void { self::$tables = self::$cols = self::$asked = []; }

    private function db(): string { return (string) $this->connection->getDatabaseName(); }

    public function hasTable($table)
    {
        if (str_contains((string) $table, '.')) return parent::hasTable($table);
        $db = $this->db();
        self::$tables[$db] ??= array_fill_keys(array_map(fn ($r) => strtolower((string) $r->t), $this->connection->select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ?', [$db])), true);
        return isset(self::$tables[$db][strtolower($this->connection->getTablePrefix() . $table)]);
    }

    public function getColumnListing($table)
    {
        if (str_contains((string) $table, '.')) return parent::getColumnListing($table);
        $db = $this->db(); $k = strtolower($this->connection->getTablePrefix() . $table);
        if (isset(self::$cols[$db][$k])) return self::$cols[$db][$k];
        if ((self::$asked[$db] = (self::$asked[$db] ?? 0) + 1) > self::ALL_AFTER && ! isset(self::$cols[$db]['*'])) {
            self::$cols[$db]['*'] = [];
            foreach ($this->connection->select('SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = ? ORDER BY table_name, ordinal_position', [$db]) as $r) $all[strtolower((string) $r->t)][] = (string) $r->c;
            self::$cols[$db] = ($all ?? []) + self::$cols[$db];
            return self::$cols[$db][$k] ??= [];
        }
        return self::$cols[$db][$k] = isset(self::$cols[$db]['*']) ? [] : parent::getColumnListing($table);
    }

    protected function build(Blueprint $blueprint) { parent::build($blueprint); self::forget(); }
}
