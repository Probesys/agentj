<?php

namespace App\Command;

use App\Milter\ProtectedLinksPolicy;
use Doctrine\ORM\EntityManagerInterface;
use MilterKit\Supervisor;
use MilterKit\WorkerOptions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

#[AsCommand(name: 'agentj:milter:worker', description: 'Run the Milter policy which protects the links of the emails')]
final class MilterWorkerCommand
{
    public function __construct(
        private readonly ProtectedLinksPolicy $policy,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(): int
    {
        require_once '/opt/milter-kit-php/autoload.php';

        // The workers are forked: they must not share the connection of the parent.
        $this->entityManager->getConnection()->close();

        $options = new WorkerOptions(socket: '/run/milter-kit-go/policy.sock', source: '/source');
        (new Supervisor($options))->run($this->policy);

        return Command::SUCCESS;
    }
}
