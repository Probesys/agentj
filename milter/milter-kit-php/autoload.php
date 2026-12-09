<?php
declare(strict_types=1);

// Bootstrap shared by the worker CLI, the AgentJ demo and tests.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MilterKit\\')) {
        $name = substr($class, strlen('MilterKit\\'));
        if (preg_match('/^[A-Za-z]+$/D', $name)) {
            $path = __DIR__ . '/src/' . $name . '.php';
            if (is_file($path)) {
                require $path;
            }
        }
    }
});
