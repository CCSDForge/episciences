<?php

declare(strict_types=1);

namespace unit\modules\support;

use Episciences\Tca\Webhook\WebhookReceiver;
use InvalidArgumentException;
use TcaController;

/**
 * The Turnitin webhook endpoint with the receiver given by the test (load TcaController first); no receiver stands for
 * an invalid TCA configuration.
 */
final class ReceiverStubTcaController extends TcaController
{
    public static ?WebhookReceiver $receiver = null;

    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return self::$receiver ?? throw new InvalidArgumentException('The Turnitin API key is empty.');
    }
}
