<?php

namespace App\Command;

use App\Milter\DemoPolicy;
use MilterKit\Supervisor;
use MilterKit\WorkerOptions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

#[AsCommand(name: 'agentj:milter:worker', description: 'Run the Milter demonstration policy')]
final class MilterWorkerCommand
{
    public function __construct(private readonly DemoPolicy $policy)
    {
    }

    public function __invoke(): int
    {
        require_once '/opt/milter-kit-php/autoload.php';

        $options = new WorkerOptions(socket: '/run/milter-kit-go/policy.sock', source: '/source');
        (new Supervisor($options))->run($this->policy);

        return Command::SUCCESS;
    }
}
