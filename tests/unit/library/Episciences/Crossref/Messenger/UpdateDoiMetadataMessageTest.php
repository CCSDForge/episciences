<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref\Messenger;

use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UpdateDoiMetadataMessageTest extends TestCase
{
    public function testTheMessageHoldsThePaperIdOnly(): void
    {
        self::assertSame(['paperId' => 42], get_object_vars(new UpdateDoiMetadataMessage(42)));
    }

    public function testANonPositivePaperIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new UpdateDoiMetadataMessage(0);
    }
}
