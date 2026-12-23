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

namespace CatalogAssistant\Deposit\Run;

use CatalogAssistant\Analysis\Run\AnalysisRunner;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositImport;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Model\ImportRun;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CsvImporter\Admin\UploadRefused;
use CsvImporter\Reader\UnreadableFileException;
use Thelia\Log\Tlog;

/**
 * Makes the preparation a request asked for, outside any transaction: the files are held by a mark that each beat
 * renews, and a failure is kept on the preparation, in the words the page shows, while the deposit is given back.
 */
final readonly class DepositImportRunner
{
    public const BEAT_SECONDS = 10;
    public const UNEXPECTED_ERROR = 'The preparation stopped on an unexpected error. Try again, and tell the person who looks after the shop if it lasts.';
    public const MODEL_REFUSED = 'The supplier model cannot be imported: %reason%';
    public const CSV_IMPORTER_DOMAIN = 'csvimporter.bo.default-twig';

    public function __construct(
        private DepositRepository $deposits,
        private ImportRunRepository $runs,
        private DepositImport $imports,
        private int $beatSeconds = self::BEAT_SECONDS,
    ) {
    }

    public function run(int $runId): void
    {
        $run = $this->runs->claim($runId);

        if (null === $run) {
            return;
        }

        // In a shop without a queue this is the web request: the merge is neither cut by the time limit of the server
        // nor by a merchant who closes the page
        ignore_user_abort(true);
        set_time_limit(0);

        try {
            $this->prepare($run);
        } catch (ImportRunLost) {
            return;
        } catch (DepositRefused $refused) {
            $this->fail($run, $refused->getMessage(), $refused->parameters);
        } catch (UploadRefused $refused) {
            $this->fail($run, $refused->getMessage(), $refused->parameters, self::CSV_IMPORTER_DOMAIN);
        } catch (UnreadableFileException) {
            $this->fail($run, AnalysisRunner::UNREADABLE_FILE, []);
        } catch (InvalidSupplierModel $refused) {
            $this->fail($run, self::MODEL_REFUSED, ['%reason%' => $refused->getMessage()]);
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('Catalog assistant: the preparation %d of the deposit %d stopped: %s', $runId, $run->getDepositId(), $failure));
            $this->fail($run, self::UNEXPECTED_ERROR, []);

            throw $failure;
        }
    }

    private function prepare(ImportRun $run): void
    {
        $deposit = $this->deposits->find($run->getDepositId()) ?? throw new DepositRefused('The deposit does not exist or was removed');
        $beat = $this->beatOf($run);
        $beat(true);

        $launched = $run->getDryRun()
            ? $this->imports->simulate($deposit, $run->getAdminId(), $beat)
            : $this->imports->import($deposit, $run->getAdminId(), $beat, $run->getPreviousImportJobId(), (bool) $run->getWithdrawAbsent(), $run->getAnnouncedAbsent());

        $this->settle($run, function () use ($run, $launched): void {
            $this->runs->finish($run, $launched['started']);
        }, false);
    }

    /**
     * @return \Closure(bool=): void beats at most once in the delay, or at once when asked to
     */
    private function beatOf(ImportRun $run): \Closure
    {
        $last = 0;

        return function (bool $now = false) use ($run, &$last): void {
            if (!$now && time() - $last < $this->beatSeconds) {
                return;
            }

            $this->runs->beat($run);
            $last = time();
        };
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function fail(ImportRun $run, string $error, array $parameters, ?string $domain = null): void
    {
        try {
            $this->settle($run, function () use ($run, $error, $parameters, $domain): void {
                $this->runs->fail($run, $error, $parameters, $domain);
            }, !$run->getDryRun());
        } catch (ImportRunLost|DepositRefused) {
            // The preparation is another's now, or the deposit was removed with it: there is nothing to say or give back
        }
    }

    /**
     * Ends the preparation and gives the files (and, on a failed import, the claim) back, all together under the lock of
     * the deposit: a request never sees an ended preparation that still holds them. The write of the preparation comes
     * first and refuses a worker that lost it, which then releases nothing.
     *
     * @param \Closure(): void $end
     */
    private function settle(ImportRun $run, \Closure $end, bool $releaseImport): void
    {
        $this->deposits->underLock($run->getDepositId(), function (Deposit $deposit) use ($run, $end, $releaseImport): void {
            $end();

            if ($releaseImport) {
                $this->deposits->releaseImport($deposit->id, $run->getPreviousImportJobId());
            }

            $this->deposits->releaseFiles($deposit->id);
        });
    }
}
