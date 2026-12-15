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

namespace CatalogAssistant\Tests\Integration\Analysis\Run;

use CatalogAssistant\Ai\CallObserver;
use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\Analysis\AnalysisInterpreter;
use CatalogAssistant\Analysis\AnswerApplier;
use CatalogAssistant\Analysis\DepositAnalyzer;
use CatalogAssistant\Analysis\DepositInput;
use CatalogAssistant\Analysis\FileAnalyzer;
use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\Analysis\MarkPlanner;
use CatalogAssistant\Analysis\NewValueResolver;
use CatalogAssistant\Analysis\ProfileRows;
use CatalogAssistant\Analysis\ReviewMarkRepository;
use CatalogAssistant\Analysis\Run\AnalysisLauncher;
use CatalogAssistant\Analysis\Run\AnalysisOutcomeSerializer;
use CatalogAssistant\Analysis\Run\AnalysisRunner;
use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Analysis\SeriesArranger;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Analysis\ValueMatcher;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Model\AnalysisRun;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Model\Deposit;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\Map\AnalysisRunTableMap;
use CatalogAssistant\Model\Map\DepositTableMap;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Integration\Analysis\AnalysisFixtures;
use CatalogAssistant\Tests\Integration\Writing\RecordingBus;
use CatalogAssistant\Tests\TemporaryDirectory;
use CsvImporter\Mapping\MappingValidator;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiResponse;

/**
 * The background analysis wired on the database of the test and a scripted gateway. Deposits are rows of the model, not
 * made by the deposit store.
 */
trait RunFixtures
{
    use AnalysisFixtures;
    use TemporaryDirectory;

    /**
     * @param list<DepositInput> $inputs
     */
    private function storeDeposit(array $inputs, ?int $supplierModelId = null, ?string $modelName = null): Deposit
    {
        $files = array_map(static fn (DepositInput $input): array => ['path' => $input->path, 'name' => $input->name, 'size' => (int) filesize($input->path), 'sha256' => hash_file('sha256', $input->path)], $inputs);

        $deposit = (new Deposit())
            ->setSupplierModelId($supplierModelId)
            ->setModelName($modelName)
            ->setFiles(json_encode($files, \JSON_THROW_ON_ERROR));
        $deposit->save();

        return $deposit;
    }

    private function runner(AiGatewayInterface $gateway): AnalysisRunner
    {
        $observer = new CallObserver();

        return new AnalysisRunner(new AnalysisRunRepository(), new DepositRepository(), $this->analyzerOn($gateway, $observer), new AnalysisOutcomeSerializer(), $observer);
    }

    /**
     * The analyzer of AnalysisFixtures, on any gateway: a test may wrap the scripted one to act between two calls.
     */
    private function analyzerOn(AiGatewayInterface $gateway, ?CallObserver $observer = null): DepositAnalyzer
    {
        $caller = new StructuredCaller($gateway, $observer ?? new CallObserver());
        $profiles = new ProfileGenerator(new MappingValidator(), $this->ruleFactory());

        return new DepositAnalyzer(
            new FileSampler($this->opener()),
            new SupplierModelRepository(),
            new SupplierRecognizer(),
            new ShopReferential(),
            new FileAnalyzer($caller, new FileSampler($this->opener()), new AnalysisInterpreter($this->ruleFactory(), $profiles, $this->applier())),
            new NewValueResolver($this->opener(), $this->ruleFactory(), new ValueMatcher($caller), $this->applier(), new ProfileRows($this->opener(), $this->ruleFactory()), $profiles),
            new SeriesArranger(),
            new AnswerApplier(),
            new MarkPlanner(),
            new ReviewMarkRepository(),
            new SeriesRepository(),
        );
    }

    private function launcher(RecordingBus $bus): AnalysisLauncher
    {
        return new AnalysisLauncher(new AnalysisRunRepository(), $bus);
    }

    private function reloaded(int $runId): AnalysisRun
    {
        AnalysisRunTableMap::clearInstancePool();

        return AnalysisRunQuery::create()->findPk($runId);
    }

    private function ageTheBeat(int $runId, string $age = '-1 hour'): void
    {
        AnalysisRunQuery::create()->filterById($runId)->update(['HeartbeatAt' => (new \DateTimeImmutable($age))->format('Y-m-d H:i:s')]);
        AnalysisRunTableMap::clearInstancePool();
    }

    private function modelOfDeposit(int $depositId): ?int
    {
        DepositTableMap::clearInstancePool();

        return DepositQuery::create()->findPk($depositId)->getSupplierModelId();
    }

    /**
     * @param callable(): void $before run before each call
     */
    private function hooked(ScriptedGateway $inner, callable $before): AiGatewayInterface
    {
        return new class($inner, $before) implements AiGatewayInterface {
            /** @param callable(): void $before */
            public function __construct(private readonly ScriptedGateway $inner, private $before)
            {
            }

            public function complete(AiRequest $request): AiResponse
            {
                ($this->before)();

                return $this->inner->complete($request);
            }

            public function stream(AiRequest $request): iterable
            {
                return $this->inner->stream($request);
            }
        };
    }
}
