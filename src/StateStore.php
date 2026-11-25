<?php
declare(strict_types=1);

namespace RestHarness;

class StateStore
{
    private string $path;
    private array $state = [];

    public function __construct(string $path)
    {
        $this->path = $path;

        if (is_file($path)) {
            $json = json_decode(file_get_contents($path), true);
            if (is_array($json)) {
                $this->state = $json;
            }
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->state[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->state[$key] = $value;
        $this->persist();
    }

    public function all(): array
    {
        return $this->state;
    }

    private function persist(): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents(
            $this->path,
            json_encode($this->state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }
}
