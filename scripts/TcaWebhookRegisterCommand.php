<?php

declare(strict_types=1);

require_once __DIR__ . '/Command/AbstractTcaCommand.php';

use Episciences\Tca\Dto\Webhook;
use Episciences\Tca\Dto\WebhookEventType;
use Episciences\Tca\Exception\TcaApiException;
use scripts\Command\AbstractTcaCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Registers the platform webhook at Turnitin (spec §4.6, §4.11), idempotently: lists the registered webhooks, and only
 * registers ours when no webhook has its URL yet.
 *
 * The signing secret is TCA.WEBHOOK_SECRET of config/pwd.json (base64), chosen by the operators and sent to Turnitin
 * only here. Turnitin never returns it: to change it, delete the webhook in the Turnitin console, update pwd.json, run
 * this command again (updating a webhook is out of scope, spec §4.0).
 *
 * Usage: php scripts/console.php tca:webhook:register --url=https://<portal host>/tca/webhook [--dry-run]
 */
#[AsCommand(name: 'tca:webhook:register', description: 'Register the platform Turnitin webhook (idempotent)')]
class TcaWebhookRegisterCommand extends AbstractTcaCommand
{
    public const string DESCRIPTION = 'Episciences';

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'Callback URL: https://<portal host>/tca/webhook')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the webhooks and show what would be registered');
    }

    #[\Override]
    protected function handle(SymfonyStyle $io, InputInterface $input): int
    {
        $url = (string)$input->getOption('url');

        if (!$this->isCallbackUrl($url)) {
            $io->error('--url must be the HTTPS URL of the webhook endpoint, e.g. https://www.episciences.org/tca/webhook.');
            return Command::INVALID;
        }

        if ($this->services()->config()->webhookSecret === '') {
            $io->error('TCA.WEBHOOK_SECRET is empty in config/pwd.json: set it first (e.g. the output of `openssl rand -base64 32`).');
            return Command::FAILURE;
        }

        return $this->register($io, $url, (bool)$input->getOption('dry-run'));
    }

    /**
     * @throws TcaApiException
     */
    private function register(SymfonyStyle $io, string $url, bool $dryRun): int
    {
        $client = $this->services()->client();
        $webhooks = $client->listWebhooks();
        $io->table(['Id', 'URL', 'Events'], array_map(static fn(Webhook $w): array => [$w->id, $w->url, implode(', ', $w->eventTypes)], $webhooks));
        $existing = array_values(array_filter($webhooks, static fn(Webhook $w): bool => $w->url === $url));

        if ($existing !== []) {
            return $this->checkExisting($io, $existing[0]);
        }

        $events = WebhookEventType::subscribed();
        $names = implode(', ', array_map(static fn(WebhookEventType $type): string => $type->value, $events));

        if ($dryRun) {
            $io->note(sprintf('Would register %s for %s. Nothing changed.', $url, $names));
            return Command::SUCCESS;
        }

        $webhook = $client->createWebhook($url, $this->services()->config()->webhookSecret, $events, self::DESCRIPTION);
        $io->success(sprintf('Webhook %s registered for %s.', $webhook->id, $names));

        return Command::SUCCESS;
    }

    private function checkExisting(SymfonyStyle $io, Webhook $webhook): int
    {
        $missing = array_filter(WebhookEventType::subscribed(), static fn(WebhookEventType $type): bool => !$webhook->subscribesTo($type));

        if ($missing === []) {
            $io->success(sprintf('Already registered (webhook %s): nothing to do.', $webhook->id));
            return Command::SUCCESS;
        }

        $io->error(sprintf(
            'Webhook %s has this URL but does not receive %s: delete it in the Turnitin console, then run this command again.',
            $webhook->id,
            implode(', ', array_map(static fn(WebhookEventType $type): string => $type->value, $missing))
        ));

        return Command::FAILURE;
    }

    private function isCallbackUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== '' && !isset($parts['user']) && !isset($parts['pass']);
    }
}
