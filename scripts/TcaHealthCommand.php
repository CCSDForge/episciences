<?php

declare(strict_types=1);

require_once __DIR__ . '/Command/AbstractTcaCommand.php';

use Episciences\Tca\Dto\FeaturesEnabled;
use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\Request\SimilarityRequest;
use Episciences\Tca\TcaServices;
use scripts\Command\AbstractTcaCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Checks the Turnitin configuration and license (spec §4.3, §4.11): calls features-enabled, refreshes its cache,
 * lists the licensed repositories and exclusions, and reports every configured option the license does not cover.
 *
 * Exit code 0 when everything is covered, 1 otherwise (unreachable tenant, invalid key, EULA required,
 * unsupported option), so that it can be used by monitoring. A single attempt: no retry wait.
 *
 * Usage: php scripts/console.php tca:health
 */
#[AsCommand(name: 'tca:health', description: 'Check the Turnitin (TCA) credentials and the features covered by the license')]
class TcaHealthCommand extends AbstractTcaCommand
{
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $this->bootstrap();
            $features = $this->services()->featureDiscovery()->refresh();
        } catch (InvalidArgumentException | TcaApiException $e) {
            return $this->reportFailure($io, $e);
        }

        $this->printFeatures($io, $features);

        return $this->printDiagnosis($io, $features) ? Command::SUCCESS : Command::FAILURE;
    }

    #[\Override]
    protected function createServices(): TcaServices
    {
        // Monitoring needs a quick answer, not five attempts spread over minutes
        return TcaServices::fromConstants(new RetryPolicy(maxAttempts: 1));
    }

    private function printFeatures(SymfonyStyle $io, FeaturesEnabled $features): void
    {
        $io->definitionList(
            ['Product' => $features->productName ?? '-'],
            ['Access options' => implode(', ', $features->accessOptions) ?: '-'],
            ['EULA required' => $features->requireEula ? 'yes' : 'no']
        );

        $configured = (new SimilarityRequest())->searchRepositories;
        $io->table(
            ['Search repository', 'Licensed', 'Sent'],
            array_map(
                static fn(string $repository): array => [
                    $repository,
                    $features->supportsRepository($repository) ? 'yes' : 'NO',
                    in_array($repository, $configured, true) ? 'yes' : 'no',
                ],
                array_values(array_unique([...$configured, ...$features->searchRepositories]))
            )
        );

        $rows = [];

        foreach ($features->viewSettings as $name => $enabled) {
            $rows[] = [$name, $enabled ? 'yes' : 'no'];
        }

        $io->table(['Exclusion option', 'Licensed'], $rows);
    }

    /**
     * @return bool true when the configuration is fully covered by the license
     */
    private function printDiagnosis(SymfonyStyle $io, FeaturesEnabled $features): bool
    {
        $healthy = true;

        if ($features->requireEula) {
            $io->error('The tenant requires the EULA (tenant.require_eula is true): not expected under the Crossref agreement, contact Turnitin.');
            $healthy = false;
        }

        $unsupported = $features->unsupportedOptions(new SimilarityRequest());

        if ($unsupported !== []) {
            $io->warning('Configured options not covered by the license (silently ignored by Turnitin): ' . implode(', ', $unsupported));
            $healthy = false;
        }

        if ($healthy) {
            $io->success('Turnitin credentials valid; every configured option is covered by the license.');
        }

        return $healthy;
    }
}
