<?php

declare(strict_types=1);

use EnrolmentSync\Database\Database;
use EnrolmentSync\Database\DatabaseConfig;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\PreviewStore;
use EnrolmentSync\Http\Request;
use Pdo\Pgsql;

require __DIR__ . '/../vendor/autoload.php';

// PHP would stop a very large import after 30 seconds of processor time.
set_time_limit(0);

$api = new Api(
    static fn (): Pgsql => Database::connect(DatabaseConfig::fromEnvironment(getenv())),
    new PreviewStore(getenv('UPLOADS_DIR') ?: __DIR__ . '/../uploads'),
);

$api->handle(Request::fromGlobals())->send();
