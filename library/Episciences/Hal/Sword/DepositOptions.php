<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

/**
 * Options of a request that changes HAL. By default, HAL refuses a document whose title it already holds.
 */
final readonly class DepositOptions
{
    /**
     * @param OnBehalfOf|null $onBehalfOf null: the account of the API owns the deposit
     * @param bool $test HAL checks the request without doing it
     * @param bool $allowDuplicateTitle deposit even when HAL already holds this title
     * @param list<Completion> $completions
     */
    public function __construct(
        public ?OnBehalfOf $onBehalfOf = null,
        public bool $test = false,
        public bool $allowDuplicateTitle = false,
        public array $completions = [],
        public bool $exportToArxiv = false,
        public bool $exportToPmc = false,
        public bool $hideInOai = false,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function depositHeaders(): array
    {
        $headers = $this->ownerHeaders();
        $headers['ForceDoublonByTitle'] = $this->allowDuplicateTitle ? '1' : '0';

        if ($this->completions !== []) {
            $headers['X-Allow-Completion'] = implode(',', array_map(
                static fn(Completion $completion): string => $completion->value,
                $this->completions
            ));
        }

        $flags = [
            'Export-To-Arxiv' => $this->exportToArxiv,
            'Export-To-PMC' => $this->exportToPmc,
            'Hide-In-OAI' => $this->hideInOai,
        ];

        foreach (array_keys(array_filter($flags)) as $name) {
            $headers[$name] = 'true';
        }

        return $headers;
    }

    /**
     * Headers shared by every request that changes HAL
     *
     * @return array<string, string>
     */
    public function ownerHeaders(): array
    {
        $headers = [];

        if ($this->onBehalfOf !== null) {
            $headers['On-Behalf-Of'] = $this->onBehalfOf->toHeader();
        }

        if ($this->test) {
            $headers['X-test'] = '1';
        }

        return $headers;
    }
}
