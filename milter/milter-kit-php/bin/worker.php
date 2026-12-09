<?php
declare(strict_types=1);
require dirname(__DIR__) . '/autoload.php';

if (count($argv) !== 3) { throw new InvalidArgumentException('Usage: worker.php config.json policy.php'); }
$options = new MilterKit\WorkerOptions(...MilterKit\StrictJson::object(file_get_contents($argv[1])));
$policy = require $argv[2];
if (!is_callable($policy)) { throw new InvalidArgumentException('Policy file must return a callable(Session): void'); }
(new MilterKit\Supervisor($options))->run($policy);
