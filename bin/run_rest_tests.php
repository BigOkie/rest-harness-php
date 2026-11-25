#!/usr/bin/env php
<?php
declare(strict_types=1);

use RestHarness\{RestClient, CsvLogger, StateStore, ScenarioRunner};

require dirname(__DIR__) . '/vendor/autoload.php';

$BASE = dirname(__DIR__);

// All auth-related options are optional; we'll validate strictly based on scenarios.
$opts = getopt('', [
    'env::',           // optional
    'auth::',          // optional
    'basic-user:',     // if present -> must have value
    'basic-password:', // if present -> must have value
    'hmac-user:',      // if present -> must have value
    'hmac-secret:',    // if present -> must have value
    'hmac-debug',      // flag
    'template-ref:',   // if present -> must have value
    'scenario:',       // if present -> must have value
    'csv-log:',        // if present -> must have value
    'base-url:',       // optional endpoint override
    'state-file:',
]);


if ($opts === false) {
    fwrite(STDERR, "Failed to parse CLI options.\n");
    exit(1);
}


$env = strtolower($opts['env'] ?? 'staging');

$baseUrl = match ($env) {
    'staging' => 'https://secure-staging.shieldconex.com/api',
    'cert'    => 'https://secure-cert.shieldconex.com/api',
    'prod'    => 'https://secure.shieldconex.com/api',
    default   => null,
};

if ($baseUrl === null) {
    fwrite(STDERR, "Invalid environment: {$env}\n");
    exit(1);
}

// Allow an explicit endpoint override for location-based routing.
if (isset($opts['base-url'])) {
    $override = trim($opts['base-url']);

    if (!filter_var($override, FILTER_VALIDATE_URL) ||
        parse_url($override, PHP_URL_SCHEME) !== 'https') {
        fwrite(STDERR, "Invalid --base-url: HTTPS URL required.\n");
        exit(1);
    }

    $baseUrl = rtrim($override, '/');
}
$authMode = strtolower($opts['auth'] ?? 'basic');
if (!in_array($authMode, ['basic', 'hmac'], true)) {
    fwrite(STDERR, "Invalid --auth mode '{$authMode}', defaulting to 'basic'\n");
    $authMode = 'basic';
}

// ----- Scenario file resolution -------------------------------------------

$scenarioOpt = $opts['scenario'] ?? null;

if ($scenarioOpt === null || $scenarioOpt === '') {
    // Fall back to default under project root
    $scenarioFile = $BASE . '/scenarios/rest_scenarios.json';
} else {
    // If absolute path, use as-is; otherwise treat as relative to project root
    if ($scenarioOpt[0] === '/') {
        $scenarioFile = $scenarioOpt;
    } else {
        $scenarioFile = $BASE . '/' . ltrim($scenarioOpt, '/');
    }
}

$csvLog = $opts['csv-log'] ?? sprintf(
    '%s/logs/rest_regress_%s.csv',
    $BASE,
    date('Ymd_His')
);

$templateRef = $opts['template-ref'] ?? null;

// Debug line so we SEE what scenario file it's attempting to use
fwrite(STDERR, "Using scenario file: {$scenarioFile}\n");

if (!is_file($scenarioFile)) {
    fwrite(STDERR, "Scenario file not found: {$scenarioFile}\n");
    exit(1);
}

$scenarioJson = file_get_contents($scenarioFile);
if ($scenarioJson === false) {
    fwrite(STDERR, "Failed to read scenario file: {$scenarioFile}\n");
    exit(1);
}

$scenarios = json_decode($scenarioJson, true);
if (!is_array($scenarios)) {
    fwrite(STDERR, "Failed to decode JSON from {$scenarioFile}\n");
    exit(1);
}

// Determine which auth modes are actually needed by scenarios (strict).
$needsBasic = false;
$needsHmac  = false;

foreach ($scenarios as $sc) {
    if (!is_array($sc)) {
        continue;
    }
    $scenarioAuth = isset($sc['auth']) ? strtolower((string)$sc['auth']) : $authMode;
    if (!in_array($scenarioAuth, ['basic', 'hmac'], true)) {
        $scenarioAuth = $authMode;
    }
    if ($scenarioAuth === 'basic') {
        $needsBasic = true;
    } elseif ($scenarioAuth === 'hmac') {
        $needsHmac = true;
    }
}

// Strict validation of credentials based on what is needed.
if ($needsBasic) {
    if (empty($opts['basic-user']) || empty($opts['basic-password'])) {
        fwrite(STDERR, <<<TXT
ERROR: BASIC auth credentials are required but not fully provided.

  Needed because at least one scenario uses auth "basic" (or default --auth=basic).
  Please provide:
    --basic-user     Partner ID for BASIC authentication
    --basic-password Partner key for BASIC authentication

TXT
        );
        exit(1);
    }
}

$hmacUser = $opts['hmac-user'] ?? '';
$hmacSecretDecoded = '';
if ($needsHmac) {
    if (empty($opts['hmac-user']) || empty($opts['hmac-secret'])) {
        fwrite(STDERR, <<<TXT
ERROR: HMAC auth credentials are required but not fully provided.

  Needed because at least one scenario uses auth "hmac" (or default --auth=hmac).
  Please provide:
    --hmac-user      Partner ID for HMAC authentication
    --hmac-secret    Base64-encoded HMAC secret key

TXT
        );
        exit(1);
    }

    $hmacUser = $opts['hmac-user'];
    $hmacSecretDecoded = base64_decode($opts['hmac-secret'], true);
    if ($hmacSecretDecoded === false) {
        fwrite(STDERR, "ERROR: HMAC secret is not valid base64\n");
        exit(1);
    }
}

$hmacDebug = isset($opts['hmac-debug']);

$stateFile = $opts['state-file'] ?? "$BASE/var/state.json";
$state = new StateStore($stateFile);
if ($templateRef !== null) {
    $state->set('TEMPLATE_REF', $templateRef);
}

$log    = new CsvLogger($csvLog);
$client = new RestClient(
    $baseUrl,
    $opts['basic-user'] ?? '',
    $opts['basic-password'] ?? '',
    $hmacUser,
    $hmacSecretDecoded,
    $authMode,
    $hmacDebug
);
$runner = new ScenarioRunner($client, $state, $log, $env, $authMode);

echo "=== REST Harness (env=$env, baseUrl=$baseUrl, default auth=$authMode";
echo $hmacDebug ? ", HMAC debug=on" : "";
echo ") ===\n";

$passed = 0;
$failed = 0;

foreach ($scenarios as $sc) {
    $ok = $runner->runScenario($sc);
    if ($ok) {
        $passed++;
    } else {
        $failed++;
    }
}

echo "\nDone. Passed: $passed  Failed: $failed\n";
echo "CSV: $csvLog\n";

exit($failed > 0 ? 1 : 0);
