<?php

namespace App\Command;

use App\Repository\SenderRuleRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'agentj:enforce-domain-bans',
    description: "Delete the users' rules covered by a ban set on their domain",
)]
class EnforceDomainBansCommand extends Command
{
    public function __construct(
        private SenderRuleRepository $senderRuleRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the rules that would be deleted');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        $rows = [];
        $deletedCount = 0;

        foreach ($this->senderRuleRepository->findDomainBans() as $domainBan) {
            $domain = $domainBan->getUser()?->getDomain();
            if (!$domain) {
                continue;
            }

            $banRuleAddress = $domainBan->getSenderRuleAddress();
            $coveredRules = $this->senderRuleRepository->findDomainUsersRulesCoveredByBan($domain, $banRuleAddress);

            foreach ($coveredRules as $coveredRule) {
                // A rule can be covered by several bans (address and domain).
                $key = $coveredRule->getUser()?->getId() . '-' . $coveredRule->getSenderRuleAddress()->getId();
                $rows[$key] = [
                    $coveredRule->getUser()?->getEmail(),
                    $coveredRule->getSenderRuleAddress()->getEmail(),
                    $coveredRule->getWbRule(),
                    $banRuleAddress->getEmail(),
                ];
            }

            if (!$dryRun && count($coveredRules) > 0) {
                $deletedCount += $this->senderRuleRepository->deleteDomainUsersRulesCoveredByBan(
                    $domain,
                    $banRuleAddress,
                );
            }
        }

        if (count($rows) === 0) {
            $io->success('No user rule is covered by a domain ban.');
            return Command::SUCCESS;
        }

        $io->table(['User', 'Sender', 'Rule', 'Domain ban'], array_values($rows));

        if ($dryRun) {
            $io->note(sprintf('%d rule(s) would be deleted (dry run).', count($rows)));
        } else {
            $io->success(sprintf('%d rule(s) deleted.', $deletedCount));
        }

        return Command::SUCCESS;
    }
}
