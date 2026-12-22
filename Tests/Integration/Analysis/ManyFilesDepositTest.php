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

namespace CatalogAssistant\Tests\Integration\Analysis;

use CatalogAssistant\Analysis\DepositInput;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Analysis\TooManyFileKinds;
use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Recognition\DepositFile;
use CatalogAssistant\Recognition\RecognitionStatus;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\TemporaryDirectory;
use Thelia\Test\IntegrationTestCase;

/**
 * A deposit of many files: a tariff and a sheet of characteristics for each family of products, which share the
 * reference and a few columns and differ on their characteristics.
 */
final class ManyFilesDepositTest extends IntegrationTestCase
{
    use AnalysisFixtures;
    use TemporaryDirectory;

    private const FAMILIES = 50;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();
    }

    private static function familyName(int $family, string $extension): string
    {
        return 'family '.\chr(65 + intdiv($family - 1, 26)).\chr(65 + ($family - 1) % 26).'.'.$extension;
    }

    /**
     * Each family holds the reference, the common columns and characteristics of its own; the third family alone
     * holds the column "Visor".
     *
     * @return list<string>
     */
    private static function familyHeaders(int $family): array
    {
        $own = ["Own $family a", "Own $family b", "Own $family c"];

        return ['Référence', 'Désignation', 'Matière', 'Couleur', ...$own, ...(3 === $family ? ['Visor'] : [])];
    }

    /**
     * @return list<DepositInput>
     */
    private function deposit(int $families = self::FAMILIES, string $edition = '2026', string $extension = 'csv', array $leftOut = []): array
    {
        $tariff = "Référence;Désignation;Famille;Taille;Prix vente\n";
        $files = [];

        for ($family = 1; $family <= $families; ++$family) {
            $reference = \sprintf('REF-%03d', $family);
            $tariff .= "$reference;Article $family;CASQUES JET;M;40,50\n";

            if (\in_array($family, $leftOut, true)) {
                continue;
            }

            $headers = self::familyHeaders($family);
            $cells = [$reference, "Article $family", 'Cuir', 'Noir'];

            foreach (\array_slice($headers, 4) as $header) {
                $cells[] = "value of $header";
            }

            $name = self::familyName($family, $extension);
            $files[] = new DepositInput($this->writeFile($name, implode(';', $headers)."\n".implode(';', $cells)."\n"), $name);
        }

        $name = "tarif_$edition.csv";

        return [new DepositInput($this->writeFile($name, $tariff), $name), ...$files];
    }

    /**
     * @return array<string, mixed>
     */
    private static function answer(): array
    {
        $column = static fn (string $name, string $field, ?string $featureName = null): array => ['column' => $name, 'field' => $field, 'name' => $featureName, 'locale' => null, 'certainty' => 0.95, 'reason' => 'The header says so'];
        $file = static fn (int $number, string $role): array => ['file' => $number, 'role' => $role, 'layout' => 'wide', 'key' => 'Référence', 'nameColumn' => null, 'valueColumn' => null, 'keep' => null];

        return [
            'files' => [$file(0, 'price'), $file(1, 'characteristics')],
            'decimalSeparator' => ',',
            'columns' => [
                $column('Référence', 'reference'),
                $column('Désignation', 'title'),
                $column('Famille', 'category'),
                $column('Prix vente', 'price'),
                $column('Matière', 'feature', 'Matière'),
                $column('Visor', 'feature', 'Visor'),
            ],
            'rules' => [],
            'grouping' => null,
            'defaultCategory' => null,
        ];
    }

    public function testADepositOfManyFamiliesIsDescribedByOneSampleForEachKindOfFile(): void
    {
        $gateway = new ScriptedGateway([ScriptedGateway::structured(self::answer())]);

        $analysis = $this->fileAnalyzer($gateway)->analyse('Many files', $this->deposit(), $this->shop(), 'fr_FR');

        self::assertCount(1, $gateway->requests);
        $files = array_values(array_filter($gateway->requests[0]->untrustedContents, static fn ($content): bool => str_starts_with((string) $content->reference, 'supplier file')));

        self::assertCount(2, $files, 'the tariff on one side, the fifty families on the other');
        self::assertStringContainsString('Analyse the 2 supplier file(s)', $gateway->requests[0]->messages[0]->content);
        self::assertStringContainsString('stands for 50 files', $files[1]->content);
        self::assertStringContainsString('Own 50 c', $files[1]->content, 'a header held by one file only is told');
        self::assertStringContainsString('value of Own 50 c', $files[1]->content, 'and so are its values');
        self::assertStringContainsString('Visor', $files[1]->content);
        self::assertLessThan(80000, mb_strlen($files[1]->content), 'the request stays within the bounds of one file');
        self::assertSame(['tarif_*.csv'], \array_slice($analysis->skeleton->filePatterns(), 0, 1));
        self::assertSame(['feature', 'Visor'], [$analysis->candidate->profile['columns']['Visor']['field'], $analysis->candidate->profile['columns']['Visor']['name']]);
    }

    private function assertEveryFileIsMerged(SupplierModelDefinition $model, array $deposit): void
    {
        $paths = array_map(static fn (DepositInput $input): string => $input->path, $deposit);
        $table = new WorkTable();
        $built = (new WorkFileBuilder(new DepositMerger($table, $this->opener()), $table, new WorkFileStore($this->directory())))->build($model, $paths);
        $work = (string) file_get_contents($built->path);

        foreach (range(1, self::FAMILIES) as $family) {
            self::assertStringContainsString("value of Own $family c", $work, "the file of family $family is merged");
        }
    }

    public function testEveryFileOfTheDepositIsMergedAndTheNextDepositIsRecognised(): void
    {
        foreach (['csv', 'CSV'] as $case => $extension) {
            $deposit = $this->deposit(self::FAMILIES, "202$case", $extension);
            $analysis = $this->fileAnalyzer(new ScriptedGateway([ScriptedGateway::structured(self::answer())]))->analyse('Many files', $deposit, $this->shop(), 'fr_FR');

            $this->assertEveryFileIsMerged($analysis->candidate, $deposit);

            foreach ($analysis->skeleton->files as $position => $definition) {
                $matched = array_filter($deposit, static fn (DepositInput $input): bool => SupplierRecognizer::matches((string) $definition->pattern, $input->name));

                self::assertCount(0 === $position ? 1 : self::FAMILIES, $matched, 'each definition takes its own files, never those of the other');
            }
        }

        $next = array_map(
            static fn (DepositInput $input): DepositFile => new DepositFile($input->name, explode(';', trim((string) strtok((string) file_get_contents($input->path), "\n")))),
            // the next edition of the tariff, without the third family and its column
            $this->deposit(self::FAMILIES, '2027', 'csv', [3]),
        );
        $recognition = (new SupplierRecognizer())->recognize([$analysis->skeleton], $next);

        self::assertSame(RecognitionStatus::Recognized, $recognition->status);
    }

    public function testTheSheetsOfAFamilyAreRecognisedWhenTheTariffComesAsTheSecondFile(): void
    {
        $answer = self::answer();
        $answer['files'] = [$answer['files'][1], $answer['files'][0]];
        $deposit = $this->deposit();
        $analysis = $this->fileAnalyzer(new ScriptedGateway([ScriptedGateway::structured($answer)]))->analyse('Many files', $deposit, $this->shop(), 'fr_FR');

        self::assertSame(['reference', 'designation', 'matiere', 'couleur'], $analysis->skeleton->headers, 'what every family holds');

        $files = [new DepositFile('tarif_2027.csv', ['Référence', 'Désignation', 'Famille', 'Taille', 'Prix vente'])];

        foreach ([1, 2, 7] as $family) {
            $files[] = new DepositFile(self::familyName($family, 'csv'), self::familyHeaders($family));
        }

        self::assertTrue((new SupplierRecognizer())->holdsTheGroup($analysis->skeleton, $files));
    }

    public function testADepositWhoseSeriesIsStillOpenGetsItBack(): void
    {
        $answer = self::answer();
        $answer['files'] = [$answer['files'][1], $answer['files'][0]];
        $gateway = new ScriptedGateway([ScriptedGateway::structured($answer), self::matchesAnswer([['id' => 1, 'target' => 'Casques zz > Jet zz', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Helmets']])]);
        $deposit = $this->deposit();
        $first = $this->analyzer($gateway)->analyse('Many files', $deposit, $this->locale());

        $again = $this->analyzer(new ScriptedGateway([]))->analyse('Many files', $deposit, $this->locale());

        self::assertNotNull($first->seriesId);
        self::assertSame($first->seriesId, $again->seriesId);
    }

    public function testFamiliesOfVeryUnevenWidthsAreStillAnalysed(): void
    {
        $deposit = [$this->deposit(1)[0]];

        foreach (range(1, self::FAMILIES) as $family) {
            $name = self::familyName($family, 'csv');
            $headers = ['Référence', 'Désignation', ...array_map(static fn (int $number): string => "f$family column $number", range(1, 6 + intdiv(52 * ($family - 1), 49)))];
            $deposit[] = new DepositInput($this->writeFile($name, implode(';', $headers)."\nREF-001;Article".str_repeat(';x', \count($headers) - 2)."\n"), $name);
        }

        // Eight kinds are left once the closest are put together: the answer describes each of them.
        $answer = self::answer();
        $answer['columns'] = [$answer['columns'][0], $answer['columns'][3]];
        $answer['files'] = [$answer['files'][0], ...array_map(static fn (int $number): array => ['file' => $number, 'role' => "characteristics $number"] + $answer['files'][1], range(1, 7))];
        $gateway = new ScriptedGateway([ScriptedGateway::structured($answer)]);

        $analysis = $this->fileAnalyzer($gateway)->analyse('Uneven', $deposit, $this->shop(), 'fr_FR');

        self::assertCount(1, $gateway->requests);
        self::assertStringContainsString('Analyse the 8 supplier file(s)', $gateway->requests[0]->messages[0]->content);

        foreach (\array_slice($deposit, 1) as $input) {
            $taking = array_filter($analysis->skeleton->files, static fn (FileDefinition $file): bool => SupplierRecognizer::matches((string) $file->pattern, $input->name));

            self::assertCount(1, $taking, $input->name.' is read by one definition');
        }
    }

    public function testAFileOfAStrangerWithOnlyTheCommonColumnsDoesNotGetTheOpenSeries(): void
    {
        $answer = self::answer();
        $answer['files'] = [$answer['files'][1], $answer['files'][0]];
        $gateway = new ScriptedGateway([ScriptedGateway::structured($answer), self::matchesAnswer([['id' => 1, 'target' => 'Casques zz > Jet zz', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Helmets']])]);
        $first = $this->analyzer($gateway)->analyse('Many files', $this->deposit(), $this->locale());

        self::assertNotNull($first->seriesId);
        self::assertNull((new SeriesRepository())->openIdOfProposedFiles([new DepositFile('stranger.txt', ['Référence', 'Désignation', 'Matière', 'Couleur'])]));
    }

    public function testMoreKindsOfFilesThanCanBeDescribedAreRefusedWithoutAnyRequest(): void
    {
        $deposit = [];

        foreach (range(1, 9) as $kind) {
            $name = 'kind '.\chr(64 + $kind).'.csv';
            $deposit[] = new DepositInput($this->writeFile($name, "Code $kind;Label $kind\nA;B\n"), $name);
        }

        $gateway = new ScriptedGateway([]);

        try {
            $this->fileAnalyzer($gateway)->analyse('Many kinds', $deposit, $this->shop(), 'fr_FR');
            self::fail('Nine kinds of files are too many');
        } catch (TooManyFileKinds $refused) {
            self::assertSame([9, 8], [$refused->found, $refused->maximum]);
        }

        self::assertSame([], $gateway->requests);
    }
}
