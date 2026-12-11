<?php

declare(strict_types=1);

require_once __DIR__ . '/Command/AbstractTcaCommand.php';

use scripts\Command\AbstractTcaCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Platform-wide kill switch of the Turnitin integration (spec §4.11), for a Turnitin maintenance or outage.
 *
 * While it is on: tca:submit and tca:retry refuse, the polling backstop pauses, and the worker keeps every message in
 * the queue (handled once it is off). Without option, shows whether it is on.
 *
 * Usage: php scripts/console.php tca:maintenance [--on|--off]
 */
#[AsCommand(name: 'tca:maintenance', description: 'Turn the Turnitin maintenance mode (kill switch) on or off')]
class TcaMaintenanceCommand extends AbstractTcaCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('on', null, InputOption::VALUE_NONE, 'Turn the maintenance mode on')
            ->addOption('off', null, InputOption::VALUE_NONE, 'Turn the maintenance mode off');
    }

    #[\Override]
    protected function handle(SymfonyStyle $io, InputInterface $input): int
    {
        $on = (bool)$input->getOption('on');
        $off = (bool)$input->getOption('off');

        if ($on && $off) {
            $io->error('Give --on or --off, not both.');
            return Command::INVALID;
        }

        $switch = $this->services()->maintenance();

        try {
            if ($on || $off) {
                $on ? $switch->turnOn() : $switch->turnOff();
                $this->services()->logger()->notice($on ? 'Turnitin maintenance mode turned on' : 'Turnitin maintenance mode turned off');
            }
        } catch (RuntimeException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $io->success($switch->isOn()
            ? 'Turnitin maintenance mode ON: no submission is sent, queued messages are kept.'
            : 'Turnitin maintenance mode off.');

        return Command::SUCCESS;
    }
}
