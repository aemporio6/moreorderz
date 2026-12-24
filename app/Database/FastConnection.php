<?php

namespace App\Database;

use Illuminate\Database\MariaDbConnection;

/** The database connection of a web request: Laravel's own, with the schema questions answered once (FastSchema). */
class FastConnection extends MariaDbConnection
{
    public function getSchemaBuilder()
    {
        if (is_null($this->schemaGrammar)) $this->useDefaultSchemaGrammar();
        return new FastSchema($this);
    }
}
