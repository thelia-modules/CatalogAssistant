<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace CatalogAssistant\Command;

use CatalogAssistant\Deposit\DepositPurger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs in the schedule of the shop (a worker consumes scheduler_thelia), at the time DepositPurgeSchedule reads from the
 * environment; it can also be run by hand or by a crontab.
 */
#[AsCommand(
    name: 'catalog-assistant:purge-deposits',
    description: 'Removes the deposited files kept longer than the retention of the module (setting deposit_retention_days, 7 days by default, 0 keeps them).',
)]
final class PurgeDepositsCommand extends Command
{
    public function __construct(private readonly DepositPurger $purger)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $removed = $this->purger->purge();

        (new SymfonyStyle($input, $output))->success(\sprintf('%d deposits removed.', $removed));

        return self::SUCCESS;
    }
}
