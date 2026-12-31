<?php

namespace Kanboard\Plugin\Deed\Console;

use InvalidArgumentException;
use Kanboard\Console\BaseCommand;
use Kanboard\Plugin\Deed\Model\DomainModel;
use Kanboard\Plugin\Deed\Model\SweepRunning;
use Kanboard\Plugin\Deed\Trigger\ForemanJob;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class RefreshCommand extends BaseCommand
{
    /** Foreman's lease lasts an hour, and the last lookup still has to fit in it. */
    private const BUDGET_SECONDS = 3000;

    protected function configure(): void
    {
        $this->setName('deed:refresh')
            ->setDescription('Refresh due domains on the Deed watchlist')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Refresh one watched domain by name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $domain = $input->getOption('domain');
        if ($domain === null) {
            try {
                $counts = $this->sweep();
            } catch (SweepRunning $exception) {
                $output->writeln($exception->getMessage().'. Nothing was done here.');
                return self::SUCCESS;
            } catch (Throwable $exception) {
                // Foreman's own exception for a job that is running. Foreman may be absent, so its class is not imported.
                if (!str_ends_with($exception::class, '\\LeaseHeld')) {
                    throw $exception;
                }
                $output->writeln('Foreman is refreshing domains right now. Nothing was done here.');
                return self::SUCCESS;
            }
        } else {
            try {
                $name = DomainModel::normalise($domain);
            } catch (InvalidArgumentException) {
                $output->writeln('<error>Invalid domain name.</error>');
                return self::FAILURE;
            }

            $watched = $this->deedDomainModel->getByName($name);
            if ($watched === null) {
                $output->writeln("<error>Domain is not on the watchlist: {$name}</error>");
                return self::FAILURE;
            }

            $result = $this->deedRefreshService->refresh((int) $watched['id']);
            $counts = ['refreshed' => 0, 'failed' => 0, 'skipped' => 0];
            ++$counts[match ($result['status'] ?? null) {
                'ok', 'not_found' => 'refreshed',
                'error' => 'failed',
                default => 'skipped',
            }];
        }

        $output->writeln(sprintf(
            'Refreshed %d, failed %d, skipped %d',
            $counts['refreshed'],
            $counts['failed'],
            $counts['skipped']
        ));

        return self::SUCCESS;
    }

    /** @return array{refreshed: int, failed: int, skipped: int} */
    private function sweep(): array
    {
        $sweep = fn (): array => $this->deedRefreshService->sweep(null, self::BUDGET_SECONDS);

        return isset($this->container['foreman'])
            ? $this->container['foreman']->withLease(ForemanJob::ID, $sweep)
            : $sweep();
    }
}
