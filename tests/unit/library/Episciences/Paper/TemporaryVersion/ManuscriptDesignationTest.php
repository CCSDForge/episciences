<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\TemporaryVersion;

use Episciences\Paper\TemporaryVersion\ManuscriptDesignation;
use Episciences_Paper;
use Episciences_Paper_File;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

final class ManuscriptDesignationTest extends TestCase
{
    private const int DOCID = 34;

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;
    private RecordingDbAdapter $db;
    private string $directory = '';

    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->db = new RecordingDbAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($this->db);
        $this->directory = sys_get_temp_dir() . '/manuscript-designation-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory . '/Article révisé.DOCX', 'manuscript');
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        unlink($this->directory . '/Article révisé.DOCX');
        rmdir($this->directory);
    }

    public function testTheOnlyFileIsTheManuscriptWithoutLookingForAChoice(): void
    {
        $designation = new ManuscriptDesignation(static fn(int $docId) => self::fail('no lookup expected'));

        self::assertSame('a.pdf', $designation->find($this->paper('12/["a.pdf"]')));
    }

    public function testNoFileIsTheManuscriptWithoutAChoice(): void
    {
        self::assertNull($this->designationWith(null)->find($this->paper('12/["a.pdf","b.pdf"]')));
    }

    public function testFindsTheChosenFile(): void
    {
        self::assertSame('b.pdf', $this->designationWith('b.pdf')->find($this->paper('12/["a.pdf","b.pdf"]')));
    }

    public function testIgnoresAChoiceThatIsNotAFileOfTheVersion(): void
    {
        self::assertNull($this->designationWith('gone.pdf')->find($this->paper('12/["a.pdf","b.pdf"]')));
    }

    public function testNoManuscriptForAMalformedIdentifier(): void
    {
        self::assertNull($this->designationWith('a.pdf')->find($this->paper('a.pdf')));
        self::assertNull($this->designationWith('a.pdf')->find($this->paper('12/[]')));
    }

    public function testRecordsTheFileInPlaceOfThePreviousOne(): void
    {
        $this->db->respondTo('/^INSERT INTO/i', [['affected' => 1]]);

        self::assertTrue($this->designate('Article révisé.DOCX'));

        $updates = $this->db->updates();
        self::assertCount(1, $updates);
        self::assertStringContainsString((string)self::DOCID, (string)json_encode($updates));
        $insert = $this->insertSql();
        self::assertStringContainsString("'Article révisé.DOCX'", $insert);
        self::assertStringContainsString("'/tmp_files/12/Article%20r%C3%A9vis%C3%A9.DOCX'", $insert);
        self::assertStringContainsString("'" . md5('manuscript') . "'", $insert);
        self::assertStringContainsString("'docx'", $insert);
        self::assertSame(['begin', 'commit'], $this->db->transactions());
    }

    public function testRefusesAFileOutOfTheVersionOrMissingOnTheDisk(): void
    {
        self::assertFalse($this->designate('other.pdf'));
        self::assertFalse($this->designate('missing.pdf'));
        self::assertSame([], $this->db->queries());
    }

    public function testKeepsThePreviousChoiceWhenTheRecordingFails(): void
    {
        try {
            $this->designate('Article révisé.DOCX');
            self::fail('an exception was expected');
        } catch (RuntimeException) {
            self::assertSame(['begin', 'rollback'], $this->db->transactions());
        }
    }

    private function designate(string $name): bool
    {
        $paper = $this->paper('12/["Article révisé.DOCX","missing.pdf"]');

        return (new ManuscriptDesignation())->designate($paper, $name, $this->directory);
    }

    private function insertSql(): string
    {
        foreach ($this->db->queries() as $query) {
            if (str_starts_with($query['sql'], 'INSERT INTO')) {
                return $query['sql'];
            }
        }

        self::fail('no insertion');
    }

    private function designationWith(?string $chosen): ManuscriptDesignation
    {
        $file = $chosen === null ? null : new Episciences_Paper_File(['file_name' => $chosen]);

        return new ManuscriptDesignation(static fn(int $docId): ?Episciences_Paper_File => $file);
    }

    private function paper(string $identifier): Episciences_Paper
    {
        $paper = new Episciences_Paper();
        $paper->setDocid(self::DOCID);
        $paper->setRepoid(0);
        $paper->setIdentifier($identifier);

        return $paper;
    }
}
