<?php

namespace App\Tests\Trait;

trait RestoreEnv
{
    /** @var array<string, mixed> */
    private array $originalEnv;
    /** @var array<string, mixed> */
    private array $originalServer;

    public function backupEnv(): void
    {
        $this->originalEnv = $_ENV;
        $this->originalServer = $_SERVER;
    }

    public function restoreEnv(): void
    {
        foreach (array_diff_key($_ENV, $this->originalEnv) as $key => $value) {
            putenv($key);
        }

        foreach ($this->originalEnv as $k => $v) {
            putenv("$k=$v");
        }

        $_ENV = $this->originalEnv;
        $_SERVER = $this->originalServer;
    }

    public function setEnv(string $name, mixed $value): void
    {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv('$name=$value');
    }
}
