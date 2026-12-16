<?php

namespace App\Database\LocalMySQLi;

class Connection extends \CodeIgniter\Database\MySQLi\Connection
{
    public function __construct(array $params)
    {
        $params['DBDriver'] = 'MySQLi';
        parent::__construct($params);
    }

    public function connect(bool $persistent = false)
    {
        $connection = parent::connect($persistent);
        if ($connection) {
            // The packaged demo uses grouped queries with non-aggregated columns.
            $connection->query(
                "SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', @@SESSION.sql_mode, ','), ',ONLY_FULL_GROUP_BY,', ','))"
            );
        }
        return $connection;
    }
}
