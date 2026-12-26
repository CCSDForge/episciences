<?php

declare(strict_types=1);

namespace Episciences\Crossref\Enqueue;

use Doctrine\DBAL\Schema\Table;
use Episciences\Messenger\Enqueue\AbstractDbalEnqueueFailureStore;

/**
 * Crossref deposit dispatch-failure store: adds the paperid payload column on top of
 * the generic id/action/retry_attempts/last_error/created_at/updated_at shape.
 */
final class DbalCrossrefFailureStore extends AbstractDbalEnqueueFailureStore
{
    public const TABLE_NAME = 'crossref_deposit_enqueue_failures';

    public function tableName(): string
    {
        return self::TABLE_NAME;
    }

    protected function addPayloadColumns(Table $table): void
    {
        $table->addColumn('paperid', 'integer', ['unsigned' => true]);
    }
}
