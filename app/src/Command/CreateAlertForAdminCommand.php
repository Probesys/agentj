<?php

namespace App\Command;

use App\Entity\OutMessage;
use App\Entity\SqlLimitReport;
use App\Message\CreateAlertMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:create-alert-for-admin',
    description: 'Check for new out virus messages and new limit reports and dispatch alert messages to admins.',
)]
class CreateAlertForAdminCommand extends Command
{
    private EntityManagerInterface $entityManager;
    private MessageBusInterface $messageBus;
    private LockFactory $lockFactory;

    public function __construct(
        EntityManagerInterface $entityManager,
        MessageBusInterface $messageBus,
        LockFactory $lockFactory,
    ) {
        parent::__construct();
        $this->entityManager = $entityManager;
        $this->messageBus = $messageBus;
        $this->lockFactory = $lockFactory;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // The command runs every minute: don't run it twice at the same time,
        // which would dispatch the same alerts twice.
        $lock = $this->lockFactory->createLock('create-alert-for-admin', ttl: 600);

        if (!$lock->acquire()) {
            $output->writeln("Can't acquire the create-alert-for-admin lock, the command is probably already running.");
            return Command::FAILURE;
        }

        try {
            $this->createAlerts($output);
        } finally {
            $lock->release();
        }

        return Command::SUCCESS;
    }

    private function createAlerts(OutputInterface $output): void
    {
        $output->writeln('Starting create-alert-for-admin command...', OutputInterface::VERBOSITY_VERBOSE);

        $outMessages = $this->entityManager->getRepository(OutMessage::class)->createQueryBuilder('o')
            ->where('o.content = :content')
            ->andWhere('o.processedAdmin = :processedAdmin')
            ->setParameter('content', 'V')
            ->setParameter('processedAdmin', false)
            ->getQuery()
            ->getResult();

        $output->writeln('Number of messages found: ' . count($outMessages), OutputInterface::VERBOSITY_VERBOSE);

        foreach ($outMessages as $outMessage) {
            $mailId = $outMessage->getMailId();

            $output->writeln('Creating alert for mail ID: ' . $mailId);
            $this->messageBus->dispatch(new CreateAlertMessage('out_msg', $mailId, 'admin'));

            $outMessage->setProcessedAdmin(true);
            $this->entityManager->persist($outMessage);
        }

        $this->entityManager->flush();

        $reports = $this->entityManager->getRepository(SqlLimitReport::class)->createQueryBuilder('r')
            ->select('r.id, r.mailId, r.date, r.recipientCount, r.delta, r.processedAdmin, COUNT(r) as reportCount')
            ->where('r.processedAdmin = :processedAdmin')
            ->setParameter('processedAdmin', false)
            ->groupBy('r.date')
            ->getQuery()
            ->getResult();

        $totalCount = array_reduce($reports, function ($carry, $report) {
            return $carry + $report['reportCount'];
        }, 0);

        $output->writeln('Total number of reports found: ' . $totalCount, OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln(
            'Number of unique report groups found: ' . count($reports),
            OutputInterface::VERBOSITY_VERBOSE,
        );

        foreach ($reports as $report) {
            $reportDateString = $report['date']->format('Y-m-d H:i:s');

            // Find all SqlLimitReport records with the same datetime as $report
            $queryBuilder = $this->entityManager->createQueryBuilder()
                ->add('select', 'r')
                ->add('from', 'App\Entity\SqlLimitReport r')
                ->add('where', 'r.date = :date');

            $sqlLimitReports = $queryBuilder->setParameter('date', $report['date'])
                ->getQuery()
                ->getResult();

            if (empty($sqlLimitReports)) {
                $output->writeln('No SqlLimitReport records found for date: ' . $reportDateString);
                continue;
            }

            // Mark each report as processedAdmin
            foreach ($sqlLimitReports as $sqlLimitReport) {
                $sqlLimitReport->setProcessedAdmin(true);
                $this->entityManager->persist($sqlLimitReport);
            }

            try {
                // Flush once after all updates
                $this->entityManager->flush();
                $output->writeln('Reports for date ' . $reportDateString . ' marked as processedAdmin.');

                $this->messageBus->dispatch(new CreateAlertMessage('sql_limit_report', $reportDateString, 'admin'));
            } catch (\Exception $e) {
                $output->writeln(
                    "Failed to mark reports as processedAdmin for date {$reportDateString}: {$e->getMessage()}"
                );
            }
        }

        $output->writeln('Finished create-alert-for-admin command.', OutputInterface::VERBOSITY_VERBOSE);
    }
}
