<?php

declare(strict_types=1);

namespace unit\library\Episciences;

use Episciences_Tools;
use PHPUnit\Framework\TestCase;

/**
 * getOtherTranslations() leaves out the translations matching the pattern, in every language.
 */
final class ToolsOtherTranslationsTest extends TestCase
{
    private string $path = '';

    #[\Override]
    protected function setUp(): void
    {
        // build/ of the project: ignored by git, and writable by the test user (see make test-php)
        $this->path = dirname(__DIR__, 4) . '/build/phpunit-other-translations-' . bin2hex(random_bytes(6)) . '/';
        self::assertTrue(mkdir($this->path, 0777, true), 'temporary folder created');
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->path . '*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->path . '*') ?: [] as $folder) {
            rmdir($folder);
        }
        rmdir($this->path);
    }

    public function testTheTextsOfATemplateAreLeftOutButNotThoseOfLongerKeys(): void
    {
        $others = ['custom_paper_refused_editors_copy_tpl_name' => 'Editors', 'reminder_5_mail_subject' => 'Reminder'];
        $texts = ['custom_paper_refused_tpl_name' => 'Name', 'custom_paper_refused_mail_subject' => 'Subject'] + $others;
        Episciences_Tools::writeTranslations(['en' => $texts, 'fr' => $texts], $this->path, 'mails.php');

        self::assertEquals(
            ['en' => $others, 'fr' => $others],
            Episciences_Tools::getOtherTranslations($this->path, 'mails.php', '#^custom_paper_refused#')
        );
    }

    public function testTheOtherFilesFollowThePattern(): void
    {
        Episciences_Tools::writeTranslations(['en' => ['title_5' => 'Five', 'title_55' => 'Fifty-five']], $this->path, 'news.php');

        self::assertSame(
            ['en' => ['title_55' => 'Fifty-five']],
            Episciences_Tools::getOtherTranslations($this->path, 'news', '#^(title|content)_5$#')
        );
    }
}
