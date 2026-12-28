<?php

declare(strict_types=1);

namespace Episciences\Tca\Ui;

use DateTimeImmutable;

/**
 * What the similarity check panel needs to know besides the check: it decides which buttons are offered, and the
 * endpoints refuse any other (SimilarityPanel::offers()).
 */
final readonly class PanelContext
{
    /**
     * @param bool $journalEnabled the journal switched the check on (journal settings)
     * @param bool $pdfStored the PDF report of the check is archived and readable
     * @param bool $canChange the paper may be changed: neither deleted nor removed (the page still shows it)
     * @param bool $latestVersion the version is the latest one: an earlier version is not checked again (billed)
     * @param DateTimeImmutable $now to tell a check the worker never took up
     */
    public function __construct(
        public bool $journalEnabled,
        public bool $pdfStored = false,
        public bool $canChange = true,
        public bool $latestVersion = true,
        public DateTimeImmutable $now = new DateTimeImmutable()
    ) {
    }

    public function withPdfStored(bool $pdfStored): self
    {
        return new self($this->journalEnabled, $pdfStored, $this->canChange, $this->latestVersion, $this->now);
    }

    /** A new, billable check may be started from this page. */
    public function mayStart(): bool
    {
        return $this->journalEnabled && $this->canChange && $this->latestVersion;
    }
}
