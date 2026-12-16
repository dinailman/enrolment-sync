<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

final class Database
{
    public static function connect(DatabaseConfig $config): PDO
    {
        return new PDO(
            "pgsql:host={$config->host};port={$config->port};dbname={$config->name}",
            $config->user,
            $config->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }
}
