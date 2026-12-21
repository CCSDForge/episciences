<?php

namespace Episciences\Paper\Spdx;

final class LicenseSpdxResolver
{
    public const NO_ASSERTION = 'NOASSERTION';
    public const SPDX_LICENSE_LIST_URL = 'https://spdx.org/licenses/';
    private ?array $spdxIndex = null;

    public const LICENSE_SEPARATOR = '-';

    /**
     * Repository licenses outside the SPDX list: stored like an SPDX code, with the SPDX prefix of the
     * licenses outside the list (LicenseRef-), and listed in the license table by a migration.
     * Not open licenses: they only allow the repository to distribute the document.
     */
    public const ARXIV_NONEXCLUSIVE_CODE = 'LicenseRef-arXiv-nonexclusive-distrib-1.0';
    public const ARXIV_NONEXCLUSIVE_URL = 'https://arxiv.org/licenses/nonexclusive-distrib/1.0';
    /** License assumed by arXiv for the submissions made before the license choice (1991-2003) */
    public const ARXIV_ASSUMED_CODE = 'LicenseRef-arXiv-assumed-1991-2003';
    public const ARXIV_ASSUMED_URL = 'https://arxiv.org/licenses/assumed-1991-2003';
    public const HAL_AUTHORISATION_CODE = 'LicenseRef-HAL-authorisation-1.0';
    public const HAL_AUTHORISATION_URL = 'https://about.hal.science/hal-authorisation-v1';

    /**
     * Reference URL of the codes outside the SPDX list (the others link to the SPDX list).
     * The URLs are the ones stored for the papers, which are also the keys of the license translations.
     */
    public const CUSTOM_REFERENCES = [
            self::ARXIV_NONEXCLUSIVE_CODE => self::ARXIV_NONEXCLUSIVE_URL,
            self::ARXIV_ASSUMED_CODE => self::ARXIV_ASSUMED_URL,
            self::HAL_AUTHORISATION_CODE => self::HAL_AUTHORISATION_URL,
    ];

    public function __construct(private ?LicenseProviderInterface $licenseProvider = null)
    {
        if (null === $licenseProvider) {
            $licenseProvider = new LicenseManagerWrapper();
        }

        $this->licenseProvider = $licenseProvider;
        $this->loadSpdxIndex();
    }

    public static function urlToSpdxCode(string $str): string
    {
        if (preg_match(
                '#^' . preg_quote(self::SPDX_LICENSE_LIST_URL, '#') . '([^/]+)\.html$#',
                $str,
                $matches
        )
        ) {
            return $matches[1];
        }

        return '';
    }

    /**
     * Code outside the SPDX list whose reference URL is $url (scheme, case and final slash ignored)
     *
     * @return string the code, '' if $url is not the reference of such a code
     */
    public static function customReferenceCode(string $url): string
    {
        $key = self::normalizeReference($url);

        foreach (self::CUSTOM_REFERENCES as $code => $reference) {
            if (self::normalizeReference($reference) === $key) {
                return $code;
            }
        }

        return '';
    }

    private static function normalizeReference(string $url): string
    {
        $url = strtolower(trim($url));
        $url = (string)preg_replace('#^http://#', 'https://', $url);

        return rtrim($url, '/');
    }

    /**
     * Convert license to SPDX code
     */
    public function resolve($input): string
    {

        $spdxCode = self::urlToSpdxCode($input);

        if ($spdxCode !== '') {
            // Validate the code extracted from the URL against the SPDX index and return its canonical form
            return $this->matchGnuVersion($spdxCode) ?? $this->matchSpdx($spdxCode) ?? self::NO_ASSERTION;
        }

        $norm = $this->normalize($input);

        $spdxCode = $this->matchGnuVersion($norm) ?? $this->matchSpdx($norm);

        return $spdxCode ?: self::NO_ASSERTION;
    }

    /**
     * GNU licenses (GPL, LGPL, AGPL) without "-only" or "-or-later", whose SPDX codes are deprecated: "GPL-3.0"
     * meant this version only, "GPL-3.0+" this version or any later one. A URL or a name that gives only the version
     * does not grant the later ones.
     *
     * @return string|null the current SPDX code, null if $code is not such a license or the current code is not listed
     */
    private function matchGnuVersion(string $code): ?string
    {
        if (preg_match('/^((?:a|l)?gpl-\d\.\d)(\+?)$/i', $code, $matches) !== 1) {
            return null;
        }

        return $this->matchSpdx($matches[1] . ($matches[2] === '+' ? '-or-later' : '-only'));
    }

    /**
     * Charge la base SPDX (JSON officiel)
     */
    private function loadSpdxIndex(): void
    {
        if (null !== $this->spdxIndex) {
            return;
        }

        $index = [];
        $licenseList = $this->licenseProvider?->loadSpdxCode();
        foreach ($licenseList as $code) {
            $index[strtolower($code)] = $code;
        }

        $this->spdxIndex = $index;
    }

    private function normalize(string $input): string
    {
        // Note that the normalization process converts strings to lowercase.
        $input = $this->normalizeUrl($input);

        // MIT direct
        if ($input === '/mit') {
            return 'mit';
        }

        // Creative Commons

        $processed = $this->processCreativeCommons($input);

        if ($processed !== null) {
            return $processed;
        }

        // opensource.org (licenses/ in the former URLs, license/ in the current ones)
        if (preg_match('#opensource\.org/licenses?/([a-z0-9.\-]+)#', $input, $matches)) {
            return strtolower($matches[1]);
        }

        // Etalab
        if (str_contains($input, 'etalab') && preg_match('#(\d+\.\d+)#', $input, $matches)) {
            return 'etalab-' . $matches[1];
        }

        // GNU GPL, LGPL and AGPL: the family and the version of the URL (an LGPL URL also contains "gpl-")
        if (preg_match('#gnu\.org/licenses/(?:old-licenses/)?((?:a|l)?gpl)-(\d\.\d)#', $input, $matches)) {
            return $matches[1] . self::LICENSE_SEPARATOR . $matches[2];
        }

        // apache.org

        if (str_contains($input, 'apache.org') && str_contains($input, 'license') && preg_match('#license-([0-9.]+)(?:\.\w+)?$#', $input, $matches)) {
            // [0-9.]+ will automatically stop before ".xxx"
            $version = $matches[1];
            return 'Apache-' . $version;
        }

        return $this->normalizeLicenseName($input);
    }

    /**
     * License name written as text, e.g. "MIT License", "CC-BY 4.0 License", "BSD 3-Clause License":
     * the final "license" is removed and the spaces become the separator of the SPDX codes.
     * URLs are left as they are.
     */
    private function normalizeLicenseName(string $input): string
    {
        if (str_contains($input, '/')) {
            return $input;
        }

        $name = (string)preg_replace('/\s+licen[cs]e$/', '', $input);

        return (string)preg_replace('/\s+/', self::LICENSE_SEPARATOR, trim($name));
    }

    private function matchSpdx($norm, bool $strict = false): ?string
    {
        $this->loadSpdxIndex();
        $key = strtolower($norm);

        if (isset($this->spdxIndex[$key])) {

            if (!$strict) {
                return $this->spdxIndex[$key];
            }

            return ($this->spdxIndex[$key] !== $norm) ? null : $this->spdxIndex[$key];

        }

        $key = $this->urlToSpdx($norm);

        if ($key) {
            return $this->spdxIndex[strtolower($key)] ?? null;
        }

        return null;
    }

    private function resolveCc($matches): ?string
    {

        $license = $matches[1] ?? '';

        if (isset($matches[2]) && $matches[2] === '') {
            $version = 4.0;
        } else {
            $version = $matches[2];
        }

        if(!str_contains($version, '.')){
            $version .= '.0';
        }


        $parts = explode(self::LICENSE_SEPARATOR, $license);

        if (empty($parts) || $parts[0] !== 'by') {
            return null;
        }

        // remove 'by'
        array_shift($parts);

        // Licence order
        $order = ['nc', 'nd', 'sa'];

        // sort the remaining parts
        $this->sortByPositionInOrder($parts, $order);

        $suffix = $parts
                ? self::LICENSE_SEPARATOR . implode(self::LICENSE_SEPARATOR, array_map('strtolower', $parts))
                : '';

        return sprintf('cc%sby', self::LICENSE_SEPARATOR) . $suffix . self::LICENSE_SEPARATOR . $version;

    }

    private function normalizeUrl(string $url): string
    {
        $url = strtolower(trim($url));
        $url = preg_replace('#^http://#', 'https://', $url);
        return rtrim($url, '/');
    }

    private function specialSpdxMap(): array
    {
        return [
            // public Domain
                'https://creativecommons.org/choose/mark'
                => 'CC-PDDC',

                'https://creativecommons.org/publicdomain/mark/1.0'
                => 'CC-PDDC',

                'https://creativecommons.org/publicdomain/zero/1.0'
                => 'CC0-1.0',

            // Fonts

                'https://scripts.sil.org/cms/scripts/page.php?item_id=ofl_web'
                => 'OFL-1.1',

                'https://raw.githubusercontent.com/disic/politique-de-contribution-open-source/master/license'
                => 'Etalab-2.0',
        ];
    }

    private function urlToSpdx(string $url): ?string
    {
        $url = $this->normalizeUrl($url);

        $map = $this->specialSpdxMap();

        return $map[$url] ?? (self::customReferenceCode($url) ?: null);
    }

    private function processCreativeCommons(string $input): ?string
    {



        if (preg_match('#creativecommons\.org/licenses/([^/]+)/?([^/]*)#', $input, $matches)) {
            return $this->resolveCc($matches);
        }


        // CC0
        if (preg_match('#creativecommons\.org/publicdomain/zero/([^/]+)#', $input, $matches)) {
            return sprintf('cc0%s', self::LICENSE_SEPARATOR) . $matches[1];
        }

        return null;

    }

    /**
     * /Sort $parts based on the position of each element in $order.
     * @param array $itemsToSort
     * @param array $order
     * @return void
     */

    private function sortByPositionInOrder(array &$itemsToSort, array $order): void
    {
        usort($itemsToSort, static fn($a, $b) => array_search($a, $order, true) <=> array_search($b, $order, true)
        );
    }

    public function isValid(string $spdXCode, bool $strict = false): bool
    {
        return $this->matchSpdx($spdXCode, $strict) !== null;
    }


    // for test if necessary
    public function getSpdxIndex(array $index): ?array
    {
        return $this->spdxIndex;
    }
}
