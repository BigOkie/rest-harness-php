<?php
declare(strict_types=1);

namespace RestHarness;

class CsvLogger
{
    private string $path;
    private $fh;

    public function __construct(string $path)
    {
        $this->path = $path;
        $dir = dirname($path);

        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $this->fh = fopen($path, 'w');
        if (!$this->fh) {
            throw new \RuntimeException("Unable to open CSV log: $path");
        }

        fputcsv($this->fh, [
            'ts_iso', 'env', 'scenario_id', 'description',
            'method', 'path',
            'status', 'success', 'latency_ms',
            'messageId', 'traceId', 'error',
            'request_json', 'response_json'
        ]);
    }

    public function log(array $row): void
    {
        fputcsv($this->fh, $row);
    }

    public function __destruct()
    {
        if ($this->fh) {
            fclose($this->fh);
        }
    }
}
