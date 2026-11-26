<?php
declare(strict_types=1);

namespace RestHarness;

class ScenarioRunner
{
    private RestClient $client;
    private StateStore $state;
    private CsvLogger  $csv;
    private string $env;
    private string $defaultAuth; // "basic" | "hmac"

    /** @var array<string,string> */
    private array $dynamic = []; // per-scenario dynamic values

    public function __construct(RestClient $client, StateStore $state, CsvLogger $csv, string $env, string $defaultAuth = 'basic')
    {
        $this->client      = $client;
        $this->state       = $state;
        $this->csv         = $csv;
        $this->env         = $env;
        $this->defaultAuth = strtolower($defaultAuth) === 'hmac' ? 'hmac' : 'basic';
    }

    /**
     * Recursively substitute {{PLACEHOLDER}} strings in arrays/scalars.
     * Order of resolution:
     *  1) Per-scenario dynamic map (faker-like values)
     *  2) StateStore (TEMPLATE_REF, bfid, etc.)
     *  3) Generate new dynamic value (if key recognized)
     *  4) Leave as-is ({{UNKNOWN}}) for easier debugging
     */
    private function substitute(mixed $val): mixed
    {
        if (is_array($val)) {
            $out = [];
            foreach ($val as $k => $v) {
                $out[$k] = $this->substitute($v);
            }
            return $out;
        }

        if (is_string($val)) {
            return preg_replace_callback('/\{\{(\w+)\}\}/', function ($m) {
                $key = $m[1];

                // 1) Per-scenario dynamic map
                if (array_key_exists($key, $this->dynamic)) {
                    return $this->dynamic[$key];
                }

                // 2) StateStore (TEMPLATE_REF, bfid, etc.)
                $stateVal = $this->state->get($key, null);
                if ($stateVal !== null) {
                    $this->dynamic[$key] = (string)$stateVal;
                    return (string)$stateVal;
                }

                // 3) Dynamic generator for faker-style tokens
                $gen = $this->generateDynamic($key);
                if ($gen !== null) {
                    $this->dynamic[$key] = $gen;
                    return $gen;
                }

                // 4) Unknown placeholder -> leave it untouched
                return $m[0];
            }, $val);
        }

        return $val;
    }

    private function extractField(mixed $data, string $field): mixed
    {
        if (!is_array($data)) {
            return null;
        }

        // Support JSONPath-style prefix.
        if (str_starts_with($field, '$.')) {
            $field = substr($field, 2);
        }

        $parts = explode('.', $field);
        $current = $data;

        foreach ($parts as $p) {
            if (!is_array($current)) {
                return null;
            }

            // Conditional array selector:
            // values[name=card_number]
            if (preg_match('/^([^\[\]]+)\[([^=\[\]]+)=([^\[\]]+)\]$/', $p, $matches)) {
                $arrayKey = $matches[1];
                $matchKey = $matches[2];
                $matchValue = $matches[3];

                if (!isset($current[$arrayKey]) || !is_array($current[$arrayKey])) {
                    return null;
                }

                $found = false;

                foreach ($current[$arrayKey] as $item) {
                    if (
                        is_array($item)
                        && array_key_exists($matchKey, $item)
                        && is_scalar($item[$matchKey])
                        && (string) $item[$matchKey] === $matchValue
                    ) {
                        $current = $item;
                        $found = true;
                        break;
                    }
                }

                if (!$found) {
                    return null;
                }

                continue;
            }

            // Standard property or numeric array index.
            if (!array_key_exists($p, $current)) {
                return null;
            }

            $current = $current[$p];
        }

        return $current;
    }


    /**
     * Generate dynamic faker-style values used in your Bruno collection.
     * Matches your JS script semantics as closely as practical.
     */
    private function generateDynamic(string $key): ?string
    {
        switch ($key) {
            case 'mytimestamp':
                // Compact local timestamp: YYYYMMDDHHMMSS (uses PHP's local timezone)
                return date('YmdHis');

            case 'rndnm':
                // Fake full name (simple faker-like approach)
                $first = [
                    'Alice','Bob','Carol','Dave','Erin','Frank','Grace','Heidi',
                    'Ivan','Judy','Mallory','Niaj','Olivia','Peggy','Sybil','Trent'
                ];
                $last  = [
                    'Smith','Jones','Miller','Brown','Davis','Wilson','Taylor','Anderson',
                    'Thomas','Jackson','White','Harris','Martin','Thompson','Garcia','Clark'
                ];
                return $first[array_rand($first)] . ' ' . $last[array_rand($last)];

            case 'rndcc':
                // Random card: mix of Visa + old & new MasterCard BINS
                return $this->generateRandomPan();

            case 'rndexp':
            case 'rndexpff1':
                // Future expiry within the next 5 years.
                // Legacy: MMYY
                // FF1: MMYYYY
                $now = new \DateTimeImmutable('now');
                $max = $now->modify('+5 years');
                $minTs = (int)$now->format('U');
                $maxTs = (int)$max->format('U');
                $ts = random_int($minTs, $maxTs);
                $dt = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone(date_default_timezone_get()));

                return $dt->format($key === 'rndexpff1' ? 'mY' : 'my');

            case 'rndcvv':
                // 3-digit CVV
                return str_pad((string)random_int(0, 999), 3, '0', STR_PAD_LEFT);

            case 'addr':
                // Faker-style street address like "1234 Main St"
                $streetNames = [
                    'Main','Oak','Pine','Maple','Cedar','Elm','Washington','Lake',
                    'Hill','Sunset','Ridge','Park','Highland','Liberty','Chestnut'
                ];
                $suffixes = ['St','Ave','Blvd','Rd','Dr','Ln','Way','Terrace','Pl'];
                $number = random_int(100, 9999);
                $street = $streetNames[array_rand($streetNames)];
                $suf = $suffixes[array_rand($suffixes)];
                return sprintf('%d %s %s', $number, $street, $suf);

            case 'secaddr':
                // Faker-style secondary address: "Apt 402", "Suite 5B", etc.
                $labels = ['Apt','Suite','Unit','Floor'];
                $label = $labels[array_rand($labels)];
                $num = random_int(1, 999);
                $suffix = random_int(0, 1) ? chr(random_int(65, 90)) : '';
                return sprintf('%s %d%s', $label, $num, $suffix);

            case 'city':
                $cities = [
                    'Atlanta','Chicago','New York','Seattle','Austin','Denver',
                    'San Francisco','Los Angeles','Dallas','Miami','Boston','Portland',
                    'Houston','Phoenix','Minneapolis','Nashville'
                ];
                return $cities[array_rand($cities)];

            case 'state':
                // US state abbreviations
                $states = [
                    'AL','AK','AZ','AR','CA','CO','CT','DE','FL','GA','HI','ID','IL','IN',
                    'IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV',
                    'NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN',
                    'TX','UT','VT','VA','WA','WV','WI','WY'
                ];
                return $states[array_rand($states)];

            case 'zip':
                // 5-digit ZIP
                return $this->randomDigits(5);

            case 'rndbankacct':
                // 8–14 digit random account number
                $len = random_int(8, 14);
                return $this->randomDigits($len);

            case 'routing':
                // 9-digit routing number style (no checksum enforcement)
                return $this->randomDigits(9);

            case 'rndssn':
                // 9-digit SSN-like; no dashes
                return $this->randomDigits(9);

            case 'phone':
                // Continuous 10-digit string (per your API requirement)
                return $this->randomDigits(10);

            default:
                return null;
        }
    }

    /**
     * Generate a random PAN using Visa + MasterCard (old & new) BINS.
     * - Visa: prefix "4", 16 digits
     * - MasterCard old: 51–55
     * - MasterCard new: 2221–2720
     */
    private function generateRandomPan(): string
    {
        // Choose brand: 0 = Visa, 1 = MasterCard
        $brand = random_int(0, 1);

        if ($brand === 0) {
            // Visa 16-digit PAN, prefix 4
            return $this->generateLuhnCard('4', 16);
        }

        // MasterCard: choose old vs new range
        $useOld = (random_int(0, 1) === 0);

        if ($useOld) {
            // Old BIN: 51–55
            $bin = (string)random_int(51, 55);
            return $this->generateLuhnCard($bin, 16);
        }

        // New BIN range: 2221–2720
        $bin = (string)random_int(2221, 2720);
        return $this->generateLuhnCard($bin, 16);
    }

    private function randomDigits(int $len): string
    {
        $s = '';
        for ($i = 0; $i < $len; $i++) {
            $s .= (string)random_int(0, 9);
        }
        return $s;
    }

    /**
     * Generate a Luhn-valid card number with given prefix and total length.
     */
    private function generateLuhnCard(string $prefix, int $length): string
    {
        $num = $prefix;
        while (strlen($num) < $length - 1) {
            $num .= (string)random_int(0, 9);
        }

        // Luhn checksum
        $sum = 0;
        $parity = (strlen($num) + 1) % 2;
        $len = strlen($num);
        for ($i = 0; $i < $len; $i++) {
            $digit = (int)$num[$i];
            if ($i % 2 === $parity) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
        }
        $check = (10 - ($sum % 10)) % 10;

        return $num . $check;
    }

    public function runScenario(array $sc): bool
    {
        // Reset per-scenario dynamic map
        $this->dynamic = [];

        if (!isset($sc['id'], $sc['method'], $sc['path'])) {
            fwrite(STDERR, "Skipping malformed scenario (missing id/method/path)\n");
            return false;
        }

        $id          = $sc['id'];
        $description = $sc['description'] ?? '';
        $method      = $sc['method'];
        $path        = $this->substitute($sc['path']);
        $query       = $this->substitute($sc['query'] ?? []);
        $headers     = $this->substitute($sc['headers'] ?? []);
        $body        = $this->substitute($sc['body'] ?? null);

        // Auth mode: scenario "auth" overrides global default
        $scenarioAuth = isset($sc['auth']) ? strtolower((string)$sc['auth']) : $this->defaultAuth;
        if (!in_array($scenarioAuth, ['basic', 'hmac'], true)) {
            $scenarioAuth = $this->defaultAuth;
        }

        $resp = $this->client->request(
		  
            $method,
            $path,
            $query,
            $headers,
            $body,
            $scenarioAuth
        );

        // Dump full response only when debugging is enabled.
        if (getenv('REST_HARNESS_DEBUG') === '1') {
            fwrite(STDERR, "FULL RESP DEBUG for {$id}:\n");
            fwrite(STDERR, var_export($resp, true) . "\n");
        }

        $json    = $resp['json'];
        $status  = $resp['status'];
        $latMs   = $resp['latency'];
        $msgId   = is_array($json) ? ($json['messageId'] ?? null) : null;
        $traceId = is_array($json) ? ($json['traceId'] ?? null) : null;

        $success = true;
        $error   = null;

        if ($resp['error']) {
            $success = false;
            $error = $resp['error'];
        } else {
            if (isset($sc['expectStatus']) &&
                (int)$sc['expectStatus'] !== $status) {
                $success = false;
                $error = "Expected HTTP {$sc['expectStatus']}, got {$status}";
            }

            // Validate required JSON response fields.
            if ($success && isset($sc['expectJsonFields'])) {
                foreach ($sc['expectJsonFields'] as $field) {
                    if ($this->extractField($json, $field) === null) {
                        $success = false;
                        $error = "Missing or null required JSON field: {$field}";
                        break;
                    }
                }
            }

            if ($success && isset($sc['expectJsonEquals'])) {
                // Resolve dynamic and stored variables in expected values.
                $expectJsonEquals = $this->substitute($sc['expectJsonEquals']);

                foreach ($expectJsonEquals as $field => $expected) {
                    $actual = $this->extractField($json, $field);

                    if ($actual !== $expected) {
                        $success = false;
                        $error = "Mismatch $field: expected "
                               . var_export($expected, true)
                               . " got "
                               . var_export($actual, true);
                        break;
                    }
                }
            }
            // Store values from the resolved request payload.
            if ($success && isset($sc['storeRequest'])) {
                foreach ($sc['storeRequest'] as $key => $field) {
                    $val = $this->extractField($body, $field);
                    if ($val !== null) {
                        $this->state->set($key, $val);
                    }
                }
            }

            // Store values from the API response.
            if ($success && isset($sc['store'])) {
                foreach ($sc['store'] as $key => $field) {
                    $val = $this->extractField($json, $field);
                    if ($val !== null) {
                        $this->state->set($key, $val);
                    }
                }
            }
        }
        // --- DEBUG RESPONSE BLOCK (only if scenario has "debug": true and failed) ---
        if (!$success && !empty($sc['debug'])) {
            fwrite(STDERR, "    DEBUG response status: $status\n");

            // Raw body from RestClient
            $bodyRaw = $resp['body'] ?? null;

            // If JSON, pretty-print; otherwise dump raw text
            if (is_string($bodyRaw)) {
                $decoded = json_decode($bodyRaw, true);
                if (is_array($decoded)) {
                    fwrite(STDERR, "    DEBUG response body (JSON):\n");
                    fwrite(STDERR, json_encode($decoded, JSON_PRETTY_PRINT) . "\n");
                } else {
                    fwrite(STDERR, "    DEBUG response body (raw):\n");
                    fwrite(STDERR, $bodyRaw . "\n");
                }
            } else {
                fwrite(STDERR, "    DEBUG response body (non-string):\n");
                fwrite(STDERR, var_export($bodyRaw, true) . "\n");
            }
        }
        // --- END DEBUG RESPONSE BLOCK ---


        $this->csv->log([
            gmdate('c'),
            $this->env,
            $id,
            $description,
            $method,
            $path,
            $status,
            $success ? 'true' : 'false',
            sprintf('%.1f', $latMs),
            $msgId ?? '',
            $traceId ?? '',
            $error ?? '',
            $body !== null
                ? json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
                : '',
            $resp['body'] ?? ''
        ]);

        echo $success
            ? "  ✔ $id ($scenarioAuth)\n"
            : "  ✘ $id ($scenarioAuth) — $error\n";

        return $success;
    }
}
