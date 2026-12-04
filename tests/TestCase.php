<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    private const ISOLATED_POSTGRESQL_DATABASE = 'siamag_phpunit';

    private const ISOLATED_POSTGRESQL_USERNAME = 'siamag_phpunit_runner';

    protected function setUpTraits(): array
    {
        $isolatedPostgreSqlRun = getenv('SIAMAG_PHPUNIT_ISOLATED') === '1'
            || (($_ENV['SIAMAG_PHPUNIT_ISOLATED'] ?? null) === '1')
            || config('database.default') === 'pgsql';

        if ($isolatedPostgreSqlRun) {
            $this->assertIsolatedPostgreSqlDatabase();
        }

        return parent::setUpTraits();
    }

    private function assertIsolatedPostgreSqlDatabase(): void
    {
        $connection = config('database.connections.pgsql');
        $expectedHost = getenv('SIAMAG_PHPUNIT_EXPECTED_HOST');
        $expectedUsername = getenv('SIAMAG_PHPUNIT_DB_USERNAME');

        if (
            app()->environment() !== 'testing'
            || config('database.default') !== 'pgsql'
            || ! is_array($connection)
            || ($connection['database'] ?? null) !== self::ISOLATED_POSTGRESQL_DATABASE
            || ($connection['username'] ?? null) !== self::ISOLATED_POSTGRESQL_USERNAME
            || ! is_string($expectedHost)
            || $expectedHost === ''
            || $expectedUsername !== self::ISOLATED_POSTGRESQL_USERNAME
            || ! $this->isConnectionUrlEmpty('DB_URL')
            || ! $this->isConnectionUrlEmpty('DATABASE_URL')
            || (($connection['url'] ?? null) !== null && ($connection['url'] ?? null) !== '')
            || ($connection['sslmode'] ?? null) !== 'require'
        ) {
            throw new RuntimeException('PHPUnit PostgreSQL target configuration is not isolated.');
        }

        $configuredHost = $connection['host'] ?? null;

        if (! is_string($configuredHost)) {
            throw new RuntimeException('PHPUnit PostgreSQL target host is not configured.');
        }

        $normalizedHost = strtolower(rtrim(trim($configuredHost), '.'));
        $normalizedExpectedHost = strtolower(rtrim(trim($expectedHost), '.'));

        if (
            ! str_ends_with($normalizedHost, '.neon.tech')
            || str_contains($normalizedHost, '-pooler.')
            || ! hash_equals($normalizedExpectedHost, $normalizedHost)
            || ($connection['username'] ?? null) !== self::ISOLATED_POSTGRESQL_USERNAME
        ) {
            throw new RuntimeException('PHPUnit PostgreSQL endpoint or role does not match the isolated target.');
        }

        try {
            $identity = DB::connection('pgsql')->selectOne(
                'SELECT current_database() AS database_name, current_user AS role_name'
            );
        } catch (PDOException $exception) {
            throw new RuntimeException(
                'PHPUnit PostgreSQL preflight connection failed (SQLSTATE '.(string) $exception->getCode().').'
            );
        }

        if (
            ! isset($identity->database_name, $identity->role_name)
            || $identity->database_name !== self::ISOLATED_POSTGRESQL_DATABASE
            || $identity->role_name !== self::ISOLATED_POSTGRESQL_USERNAME
        ) {
            throw new RuntimeException('PHPUnit PostgreSQL server identity does not match the isolated target.');
        }
    }

    private function isConnectionUrlEmpty(string $variableName): bool
    {
        $values = [
            getenv($variableName),
            $_ENV[$variableName] ?? null,
            $_SERVER[$variableName] ?? null,
        ];

        foreach ($values as $value) {
            if (is_string($value) && $value !== '') {
                return false;
            }
        }

        return true;
    }
}
