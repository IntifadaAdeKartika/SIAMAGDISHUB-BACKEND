<?php

declare(strict_types=1);

$requiredVariables = [
    'SIAMAG_PHPUNIT_EXPECTED_HOST',
    'SIAMAG_PHPUNIT_DB_HOST',
    'SIAMAG_PHPUNIT_DB_PORT',
    'SIAMAG_PHPUNIT_DB_USERNAME',
    'SIAMAG_PHPUNIT_DB_PASSWORD',
];

$environment = [];
$environmentIsComplete = true;

foreach ($requiredVariables as $variable) {
    $value = getenv($variable);

    if ($value === false || $value === '') {
        $environmentIsComplete = false;

        continue;
    }

    $environment[$variable] = $value;
}

$databaseHost = trim($environment['SIAMAG_PHPUNIT_DB_HOST'] ?? '');
$expectedHost = trim($environment['SIAMAG_PHPUNIT_EXPECTED_HOST'] ?? '');
$normalizedDatabaseHost = strtolower(rtrim($databaseHost, '.'));
$normalizedExpectedHost = strtolower(rtrim($expectedHost, '.'));
$hostMatches = $environmentIsComplete
    && hash_equals($normalizedExpectedHost, $normalizedDatabaseHost);
$hostIsDirect = preg_match(
    '/^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+neon\.tech$/iD',
    $normalizedDatabaseHost
) === 1
    && stripos($normalizedDatabaseHost, '-pooler.') === false;
$port = filter_var(
    trim($environment['SIAMAG_PHPUNIT_DB_PORT'] ?? ''),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 65535]]
);
$portIsValid = is_int($port);
$usernameMatches = ($environment['SIAMAG_PHPUNIT_DB_USERNAME'] ?? null) === 'siamag_phpunit_runner';
$urlsAreEmpty = true;

foreach (['DB_URL', 'DATABASE_URL'] as $urlVariable) {
    $urlValue = getenv($urlVariable);

    if ($urlValue !== false && $urlValue !== '') {
        $urlsAreEmpty = false;
    }
}

$pdoPgsqlAvailable = class_exists(PDO::class)
    && in_array('pgsql', PDO::getAvailableDrivers(), true);
$preflight = [
    'ENVIRONMENT_PRESENT' => $environmentIsComplete,
    'HOST_MATCH' => $hostMatches,
    'DIRECT_NON_POOLER_HOST' => $hostIsDirect,
    'DATABASE_LITERAL' => true,
    'USERNAME_LITERAL' => $usernameMatches,
    'PORT_VALID' => $portIsValid,
    'CONNECTION_URLS_EMPTY' => $urlsAreEmpty,
    'SSL_MODE_REQUIRE' => true,
    'PDO_PGSQL_AVAILABLE' => $pdoPgsqlAvailable,
];

foreach ($preflight as $check => $passed) {
    echo $check.'='.($passed ? 'PASS' : 'FAIL').PHP_EOL;
}

if (in_array(false, $preflight, true)) {
    echo 'CONNECTION=NOT_ATTEMPTED'.PHP_EOL;
    exit(2);
}

$dsn = 'pgsql:host='.$normalizedDatabaseHost.';port='.$port.';dbname=siamag_phpunit;sslmode=require';

try {
    $pdo = new PDO(
        $dsn,
        $environment['SIAMAG_PHPUNIT_DB_USERNAME'],
        $environment['SIAMAG_PHPUNIT_DB_PASSWORD'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $statement = $pdo->query(<<<'SQL'
        SELECT
            current_database() AS database_name,
            current_user AS role_name,
            current_setting('server_version') AS server_version,
            (SELECT ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()) AS ssl_active
        SQL);
    $result = $statement->fetch(PDO::FETCH_ASSOC);

    if (! is_array($result)) {
        echo 'CONNECTION=SUCCESS'.PHP_EOL;
        echo 'QUERY=FAILED'.PHP_EOL;
        exit(3);
    }

    $databaseMatches = $result['database_name'] === 'siamag_phpunit';
    $roleMatches = $result['role_name'] === 'siamag_phpunit_runner';
    $sslValue = $result['ssl_active'];
    if (is_string($sslValue)) {
        $sslValue = strtolower($sslValue);
    }

    $sslStatus = match ($sslValue) {
        true, 1, '1', 't', 'true' => 'TRUE',
        false, 0, '0', 'f', 'false' => 'FALSE',
        default => 'UNKNOWN',
    };

    echo 'CONNECTION=SUCCESS'.PHP_EOL;
    echo 'PDO_DRIVER='.($driver === 'pgsql' ? 'pgsql' : 'OTHER').PHP_EOL;
    echo 'DATABASE_MATCH='.($databaseMatches ? 'PASS' : 'FAIL').PHP_EOL;
    echo 'ROLE_MATCH='.($roleMatches ? 'PASS' : 'FAIL').PHP_EOL;
    echo 'SERVER_VERSION='.$result['server_version'].PHP_EOL;
    echo 'PG_STAT_SSL='.$sslStatus.PHP_EOL;

    if (! $databaseMatches || ! $roleMatches || $driver !== 'pgsql') {
        exit(4);
    }
} catch (PDOException $exception) {
    echo 'CONNECTION=FAILED'.PHP_EOL;

    if (preg_match('/^[0-9A-Z]{5}$/', (string) $exception->getCode()) === 1) {
        echo 'SQLSTATE='.$exception->getCode().PHP_EOL;
    }

    exit(5);
}
