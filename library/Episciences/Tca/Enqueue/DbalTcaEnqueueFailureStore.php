<?php

declare(strict_types=1);

namespace Episciences\Tca\Enqueue;

use Doctrine\DBAL\Schema\Table;
use Episciences\Messenger\Enqueue\AbstractDbalEnqueueFailureStore;

/**
 * Turnitin dispatch-failure store: a message that could not even be put in the queue (database unavailable while
 * sending) is kept here, to be replayed with episciences:queue --transport=tca --retry-dispatch-failure.
 * The payload columns hold what TcaQueue::payload() writes and what TcaProfile::rebuildMessage() reads back.
 */
final class DbalTcaEnqueueFailureStore extends AbstractDbalEnqueueFailureStore
{
    public const string TABLE_NAME = 'tca_enqueue_failures';

    #[\Override]
    public function tableName(): string
    {
        return self::TABLE_NAME;
    }

    #[\Override]
    protected function addPayloadColumns(Table $table): void
    {
        $table->addColumn('check_id', 'integer', ['unsigned' => true, 'notnull' => false]);
        $table->addColumn('docid', 'integer', ['unsigned' => true, 'notnull' => false]);
        $table->addColumn('submission_id', 'string', ['length' => 64, 'notnull' => false]);
        $table->addColumn('pdf_id', 'string', ['length' => 64, 'notnull' => false]);
        $table->addColumn('status', 'string', ['length' => 30, 'notnull' => false]);
        $table->addColumn('error_code', 'string', ['length' => 40, 'notnull' => false]);
        $table->addColumn('capabilities', 'string', ['length' => 255, 'notnull' => false]);
        $table->addColumn('webhook_event_id', 'bigint', ['unsigned' => true, 'notnull' => false]);
    }
}
