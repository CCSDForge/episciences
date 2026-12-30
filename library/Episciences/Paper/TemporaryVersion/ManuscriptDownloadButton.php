<?php

declare(strict_types=1);

namespace Episciences\Paper\TemporaryVersion;

use Ccsd_Tools;
use Episciences\Trait\UrlBuilder;
use Episciences_Paper;
use Episciences_Tools;

/**
 * Download button of a temporary version, in the header of the paper: like the one of a version from a repository,
 * but for the manuscript. The other files are in the files panel, below the header.
 */
final readonly class ManuscriptDownloadButton
{
    use UrlBuilder;

    public function __construct(private ManuscriptDesignation $designation = new ManuscriptDesignation())
    {
    }

    /**
     * @param bool|null $isReadable whether the user may read the files, looked up when null
     * @return string HTML, empty for a version without files or for a user who may not read them. The button is hidden
     *         as long as no manuscript is designated: public/js/paper/edit_master_file.js shows it once the choice is
     *         made.
     */
    public function render(Episciences_Paper $paper, ?bool $isReadable = null): string
    {
        $files = FileList::fromIdentifier((string) $paper->getIdentifier());

        if (!$paper->isTmp() || $files === null || $files->names === []) {
            return '';
        }

        if (!($isReadable ?? FileAccess::isReadableByLoggedUser($files->paperId))) {
            return '';
        }

        $manuscript = $this->designation->find($paper);

        return self::link(
            $manuscript === null ? null : self::prefixPath(Episciences_Tools::buildTmpFileUrl($files->paperId, $manuscript))
        );
    }

    /**
     * Button of a page with its own links to the files (e.g. an invitation) and without the choice of the manuscript
     *
     * @param array<string, string> $fileUrls links to the files, by name
     * @return string HTML, empty when no manuscript is designated
     */
    public function renderWithUrls(Episciences_Paper $paper, array $fileUrls): string
    {
        $manuscript = $paper->isTmp() ? $this->designation->find($paper) : null;
        $url = $manuscript === null ? null : ($fileUrls[$manuscript] ?? null);

        return $url === null ? '' : self::link($url);
    }

    /**
     * @param string|null $url null for a hidden button
     */
    private static function link(?string $url): string
    {
        $attributes = $url === null
            ? 'class="btn btn-primary main-file-download hidden"'
            : sprintf(
                'class="btn btn-primary main-file-download" href="%s"',
                htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
            );

        return sprintf(
            '<a %s target="_blank" rel="noopener noreferrer">'
            . '<span class="fas fa-file-download" style="margin-right: 5px" aria-hidden="true"></span>%s</a>',
            $attributes,
            htmlspecialchars(Ccsd_Tools::translate('Télécharger le manuscrit'), ENT_QUOTES, 'UTF-8')
        );
    }
}
