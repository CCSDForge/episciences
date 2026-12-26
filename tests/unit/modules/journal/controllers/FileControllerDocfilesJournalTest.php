<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use FileController;
use unit\modules\ControllerTestCase;

require_once APPLICATION_PATH . '/modules/journal/controllers/FileController.php';

final class FileControllerDocfilesJournalTest extends ControllerTestCase
{
    public function testDocumentFileIsLookedUpInThePapersOfTheJournal(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenJournal();

        $result = $this->dispatch(FileController::class, 'docfiles', $this->getRequest([
            'folder' => 'comments',
            'docId' => '888881',
            'filename' => 'letter',
            'extension' => 'pdf',
        ]));

        self::assertSame(404, $result->statusCode());
        $paperQueries = array_values(array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => str_contains($sql, 'FROM `PAPERS`')
        ));
        self::assertNotSame([], $paperQueries);
        foreach ($paperQueries as $sql) {
            self::assertMatchesRegularExpression('/\bRVID = \'?' . RVID . '\'?\b/', $sql);
        }
    }
}
