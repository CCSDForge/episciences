<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use Episciences_Paper;
use Episciences_Repositories;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Zend_Registry;

/**
 * Link of a paper to its page in the repository, whether or not it follows the URL template of the repository.
 *
 * @covers Episciences_Paper::getDocUrl
 * @covers Episciences_Paper::getOALink
 * @covers Episciences_Repositories::getDocUrl
 */
final class PaperRepositoryPageLinkTest extends TestCase
{
    private const EPRINT_REPO_ID = 19;

    private bool $hadMetadataSources = false;
    private mixed $originalMetadataSources = null;

    protected function setUp(): void
    {
        $this->hadMetadataSources = Zend_Registry::isRegistered('metadataSources');
        if ($this->hadMetadataSources) {
            $this->originalMetadataSources = Zend_Registry::get('metadataSources');
        }

        Zend_Registry::set('metadataSources', [
            (int)Episciences_Repositories::HAL_REPO_ID => [
                'name' => 'HAL',
                'type' => 'repository',
                'doc_url' => 'https://hal.science/%%IDv%%VERSION',
            ],
            self::EPRINT_REPO_ID => [
                'name' => 'Cryptology ePrint',
                'type' => 'repository',
                'doc_url' => 'https://eprint.iacr.org/archive/%%ID',
            ],
        ]);
        $this->resetRepositoriesCache();
    }

    protected function tearDown(): void
    {
        if ($this->hadMetadataSources) {
            Zend_Registry::set('metadataSources', $this->originalMetadataSources);
        } else {
            Zend_Registry::getInstance()->offsetUnset('metadataSources');
        }
        $this->resetRepositoriesCache();
    }

    public function testEprintPaperLinksToItsGeneralPage(): void
    {
        $paper = $this->paper(self::EPRINT_REPO_ID, '2026/1614/20260910:123652');

        self::assertSame('https://eprint.iacr.org/2026/1614', $paper->getDocUrl());
    }

    public function testReplacedRevisionOnEprintLinksToItsOwnPage(): void
    {
        $paper = $this->paper(self::EPRINT_REPO_ID, '2026/1654/20260916:083329');
        $paper->setRecord('<record><dc:date>2026-08-11T01:18:04Z</dc:date><dc:date>2026-10-26T07:41:26Z</dc:date></record>');

        self::assertSame('https://eprint.iacr.org/archive/2026/1654/20260916:083329', $paper->getDocUrl());
        self::assertSame('https://eprint.iacr.org/archive/2026/1654/20260916:083329', $paper->getOALink());
    }

    public function testRefusedEprintPaperLinksToItsGeneralPage(): void
    {
        $paper = $this->paper(
            self::EPRINT_REPO_ID,
            '2026/1614/20260910:123652' . Episciences_Paper::REFUSED_IDENTIFIER_SUFFIX
        );

        self::assertSame('https://eprint.iacr.org/2026/1614', $paper->getDocUrl());
    }

    public function testOtherRepositoriesUseTheirTemplate(): void
    {
        $paper = $this->paper((int)Episciences_Repositories::HAL_REPO_ID, 'hal-1');

        self::assertSame('https://hal.science/hal-1v2', $paper->getDocUrl());
    }

    private function paper(int $repoId, string $identifier): Episciences_Paper
    {
        return new Episciences_Paper([
            'withxsl' => false,
            'identifier' => $identifier,
            'version' => 2,
            'repoid' => $repoId,
        ]);
    }

    private function resetRepositoriesCache(): void
    {
        (new ReflectionProperty(Episciences_Repositories::class, '_repositories'))->setValue(null, []);
    }
}
