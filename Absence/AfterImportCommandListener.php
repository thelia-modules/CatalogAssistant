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

namespace CatalogAssistant\Absence;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Log\Tlog;

/**
 * In a shop without a queue, CsvImporter runs an import with a command, and no message is handled: what follows the
 * import is applied when that command ends. A command that refused its job, or whose import failed, is followed by
 * nothing.
 */
final readonly class AfterImportCommandListener implements EventSubscriberInterface
{
    private const COMMAND = 'csvimporter:run-job';

    public function __construct(private AbsenceApplier $applier)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::TERMINATE => 'onTerminate'];
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        if (self::COMMAND !== $event->getCommand()?->getName() || Command::SUCCESS !== $event->getExitCode()) {
            return;
        }

        $job = (string) $event->getInput()->getArgument('job');

        if (!ctype_digit($job)) {
            return;
        }

        try {
            $this->applier->apply((int) $job);
        } catch (\Throwable $failure) {
            // Nobody reads the output of this process: the page of the deposit says the products were not handled
            Tlog::getInstance()->error(\sprintf('Catalog assistant: what follows the import job %s stopped: %s', $job, $failure));
        }
    }
}
