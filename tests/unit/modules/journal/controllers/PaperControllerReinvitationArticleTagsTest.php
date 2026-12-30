<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Mail_Tags;
use Episciences_Paper;
use PaperController;
use ReflectionClass;
use ReflectionMethod;
use unit\modules\ControllerTestCase;
use Zend_View;

/**
 * Article tags of the mail reinviting a reviewer to a new version (PaperController::reinvitationArticleTags())
 */
final class PaperControllerReinvitationArticleTagsTest extends ControllerTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'PaperController');
    }

    public function testSubmissionDateIsTheOneOfTheArticleNotOfThePreviousVersion(): void
    {
        $previousVersion = $this->getMockBuilder(Episciences_Paper::class)
            ->onlyMethods(['getTitle', 'formatAuthorsMetadata'])
            ->getMock();
        $previousVersion->method('getTitle')->willReturn('A title');
        $previousVersion->method('formatAuthorsMetadata')->willReturn('An author');
        $previousVersion->setSubmission_date('2020-01-02 03:04:05');
        $previousVersion->setWhen('2021-06-07 08:09:10');

        $newVersion = new Episciences_Paper();
        $newVersion->setDocid(12);
        $newVersion->setPaperid(10);

        $controller = (new ReflectionClass(PaperController::class))->newInstanceWithoutConstructor();
        $controller->view = new class extends Zend_View {
            public function Date(string $date, ?string $locale): string
            {
                return $locale . ' ' . $date;
            }
        };

        $tags = (new ReflectionMethod(PaperController::class, 'reinvitationArticleTags'))
            ->invoke($controller, $previousVersion, $newVersion, 'en');

        self::assertSame([
            Episciences_Mail_Tags::TAG_ARTICLE_ID => 12,
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => 10,
            Episciences_Mail_Tags::TAG_ARTICLE_TITLE => 'A title',
            Episciences_Mail_Tags::TAG_AUTHORS_NAMES => 'An author',
            Episciences_Mail_Tags::TAG_PAPER_SUBMISSION_DATE => 'en 2020-01-02 03:04:05',
        ], $tags);
    }
}
