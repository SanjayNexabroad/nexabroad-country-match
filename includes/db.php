<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function getDB(): mysqli
{
    static $connection = null;

    if ($connection instanceof mysqli && @$connection->ping()) {
        return $connection;
    }

    if (DB_PASS === '') {
        throw new RuntimeException('Database credentials are not configured.');
    }

    mysqli_report(MYSQLI_REPORT_OFF);
    $connection = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($connection->connect_errno) {
        $connection = null;
        throw new RuntimeException('Database connection unavailable.');
    }

    if (!$connection->set_charset('utf8mb4')) {
        $connection->close();
        $connection = null;
        throw new RuntimeException('Database character set could not be configured.');
    }

    return $connection;
}