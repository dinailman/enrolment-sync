<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;
use Throwable;

final class Schema
{
    private const array TABLES = [
        'people' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS people (
                id                bigint      GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                email             text        NOT NULL UNIQUE,
                first_name        text        NOT NULL,
                last_name         text        NOT NULL,
                source_updated_at timestamptz NOT NULL
            )
            SQL,
        'enrolments' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS enrolments (
                person_id         bigint      NOT NULL REFERENCES people (id),
                course_code       text        NOT NULL,
                role              text        NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                starts_at         timestamptz NOT NULL,
                ends_at           timestamptz NOT NULL,
                status            text        NOT NULL CHECK (status IN ('active', 'suspended')),
                source_updated_at timestamptz NOT NULL,
                PRIMARY KEY (person_id, course_code)
            )
            SQL,
        'import_runs' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS import_runs (
                id          bigint      GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                file_name   text        NOT NULL,
                file_sha256 text        NOT NULL,
                started_at  timestamptz NOT NULL,
                finished_at timestamptz NOT NULL,
                created     integer     NOT NULL,
                updated     integer     NOT NULL,
                unchanged   integer     NOT NULL,
                skipped     integer     NOT NULL,
                conflicts   integer     NOT NULL,
                removed     integer     NOT NULL
            )
            SQL,
    ];

    public static function exists(PDO $pdo): bool
    {
        $found = $pdo->prepare('SELECT to_regclass(?) IS NOT NULL');

        foreach (array_keys(self::TABLES) as $table) {
            $found->execute([$table]);

            if ($found->fetchColumn() !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * Creates any missing tables. Existing tables and their data are left alone.
     *
     * @return list<string> The tables that now exist
     */
    public static function create(PDO $pdo): array
    {
        $pdo->beginTransaction();

        try {
            foreach (self::TABLES as $sql) {
                $pdo->exec($sql);
            }

            $pdo->commit();
        } catch (Throwable $error) {
            $pdo->rollBack();

            throw $error;
        }

        return array_keys(self::TABLES);
    }
}
