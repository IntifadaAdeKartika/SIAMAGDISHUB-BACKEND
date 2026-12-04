Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$requiredVariables = @(
    'SIAMAG_PHPUNIT_DB_HOST',
    'SIAMAG_PHPUNIT_EXPECTED_HOST',
    'SIAMAG_PHPUNIT_DB_PORT',
    'SIAMAG_PHPUNIT_DB_USERNAME',
    'SIAMAG_PHPUNIT_DB_PASSWORD'
)

$providedValues = @{}
foreach ($variableName in $requiredVariables) {
    $value = [Environment]::GetEnvironmentVariable($variableName, 'Process')
    if ([string]::IsNullOrWhiteSpace($value)) {
        throw "Required environment variable '$variableName' is missing."
    }

    $providedValues[$variableName] = $value
}

$requiredDatabase = 'siamag_phpunit'
$requiredUsername = 'siamag_phpunit_runner'
$databaseHost = $providedValues['SIAMAG_PHPUNIT_DB_HOST'].Trim().TrimEnd('.')
$expectedHost = $providedValues['SIAMAG_PHPUNIT_EXPECTED_HOST'].Trim().TrimEnd('.')
$databasePort = $providedValues['SIAMAG_PHPUNIT_DB_PORT']

if (-not [string]::Equals($providedValues['SIAMAG_PHPUNIT_DB_USERNAME'], $requiredUsername, [StringComparison]::Ordinal)) {
    throw 'The PHPUnit database role must be siamag_phpunit_runner.'
}

$existingDatabase = [Environment]::GetEnvironmentVariable('DB_DATABASE', 'Process')
if ($null -ne $existingDatabase -and $existingDatabase -cne $requiredDatabase) {
    throw 'The existing DB_DATABASE does not match the isolated PHPUnit database.'
}

$existingUsername = [Environment]::GetEnvironmentVariable('DB_USERNAME', 'Process')
if ($null -ne $existingUsername -and $existingUsername -cne $requiredUsername) {
    throw 'The existing DB_USERNAME does not match the isolated PHPUnit role.'
}

foreach ($urlVariable in @('DB_URL', 'DATABASE_URL')) {
    $urlValue = [Environment]::GetEnvironmentVariable($urlVariable, 'Process')
    if ($null -ne $urlValue -and $urlValue -cne '') {
        throw 'Connection URL environment variables must be empty for the isolated PHPUnit runner.'
    }
}

if (-not [string]::Equals($databaseHost, $expectedHost, [StringComparison]::OrdinalIgnoreCase)) {
    throw 'The PHPUnit database host does not match the separately confirmed Neon host.'
}

if ($databaseHost -notmatch '(?i)\.neon\.tech$' -or $databaseHost -match '(?i)-pooler\.') {
    throw 'The PHPUnit endpoint must be a direct Neon endpoint, not a pooler.'
}

$parsedPort = 0
if (-not [int]::TryParse($databasePort, [ref] $parsedPort) -or $parsedPort -lt 1 -or $parsedPort -gt 65535) {
    throw 'The PHPUnit database port is invalid.'
}

$repositoryRoot = Split-Path -Parent $PSScriptRoot
$databaseConfigurationPath = Join-Path $repositoryRoot 'config\database.php'
if (-not (Test-Path -LiteralPath $databaseConfigurationPath)) {
    throw 'The PostgreSQL database configuration was not found.'
}

$databaseConfiguration = Get-Content -LiteralPath $databaseConfigurationPath -Raw
$pgsqlSectionStart = $databaseConfiguration.IndexOf("'pgsql' => [", [StringComparison]::Ordinal)
if ($pgsqlSectionStart -lt 0) {
    throw 'The PostgreSQL database configuration could not be verified.'
}

$sqlsrvSectionStart = $databaseConfiguration.IndexOf("'sqlsrv' => [", $pgsqlSectionStart, [StringComparison]::Ordinal)
if ($sqlsrvSectionStart -le $pgsqlSectionStart) {
    throw 'The PostgreSQL database configuration could not be verified.'
}

$pgsqlSection = $databaseConfiguration.Substring($pgsqlSectionStart, $sqlsrvSectionStart - $pgsqlSectionStart)
if ($pgsqlSection -notmatch "(?m)^\s*'sslmode'\s*=>\s*'require'\s*,") {
    throw 'The PostgreSQL connection must require SSL.'
}

$variablesToSet = [ordered]@{
    APP_ENV = 'testing'
    DB_CONNECTION = 'pgsql'
    DB_DATABASE = $requiredDatabase
    DB_HOST = $databaseHost
    DB_PORT = $databasePort
    DB_USERNAME = $requiredUsername
    DB_PASSWORD = $providedValues['SIAMAG_PHPUNIT_DB_PASSWORD']
    DB_URL = ''
    DATABASE_URL = ''
    SIAMAG_PHPUNIT_ISOLATED = '1'
}

$previousValues = @{}
foreach ($variableName in $variablesToSet.Keys) {
    $previousValues[$variableName] = [Environment]::GetEnvironmentVariable($variableName, 'Process')
    [Environment]::SetEnvironmentVariable($variableName, $variablesToSet[$variableName], 'Process')
}

$phpExecutable = (Get-Command php -ErrorAction Stop).Source
$phpUnitExecutable = Join-Path $repositoryRoot 'vendor\bin\phpunit'
$exitCode = 1

try {
    if (-not (Test-Path -LiteralPath $phpUnitExecutable)) {
        throw 'PHPUnit executable was not found. Install project dependencies before running this script.'
    }

    Push-Location $repositoryRoot
    try {
        & $phpExecutable $phpUnitExecutable --configuration phpunit.pgsql-isolated.xml @args
        $exitCode = $LASTEXITCODE
    }
    finally {
        Pop-Location
    }
}
finally {
    foreach ($variableName in $variablesToSet.Keys) {
        [Environment]::SetEnvironmentVariable($variableName, $previousValues[$variableName], 'Process')
    }
}

exit $exitCode
