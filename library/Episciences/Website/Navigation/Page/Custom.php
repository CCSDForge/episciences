<?php

use Episciences\AppRegistry;
use Episciences\Security\AccessLog;

/**
 * Page personnalisable
 *
 */
class Episciences_Website_Navigation_Page_Custom extends Episciences_Website_Navigation_Page
{
    const PERMALIEN = 'permalien';
    /**
     * Format of a new permalink: lowercase letters without accent, digits and dashes
     */
    public const string PERMALIEN_FORMAT = '/^[a-z0-9][a-z0-9-]{0,99}$/D';
    /**
     * Max old versions of pages
     */
    const MAX_OLD_VERSIONS = 3;
    /**
     * Page éditable
     * @var boolean
     */
    protected $_editable = true;

    /**
     * Controller
     * @var string
     */
    protected $_controller = 'page';

    /**
     * Page multiple
     * @var boolean
     */
    protected $_multiple = true;

    /**
     * Lien permanent
     * @var string
     */
    protected $_permalien = '';

    /**
     * Previous permalien (before rename)
     * Used to find existing pages table entry when permalien changes
     * @var string|null
     */
    protected ?string $_previousPermalien = null;

    /**
     * Nom de la page
     * @var string
     */
    protected $_page = '';

    /**
     * Pre-loaded page data to avoid N+1 queries
     * @var Episciences_Page|null
     */
    protected ?Episciences_Page $_preloadedPage = null;

    /**
     * intialisation des options de la page
     * @param array $options
     * @see Ccsd_Website_Navigation_Page::setOptions($options)
     */
    public function setOptions($options = [])
    {
        foreach ($options as $option => $value) {
            $option = strtolower($option);
            if ($option === self::PERMALIEN) {
                $this->setPermalien($value);
            } elseif ($option === 'page') {
                $this->setPage($value);
            } elseif ($option === 'preloadedpage') {
                $this->_preloadedPage = $value;
            }
        }
        parent::setOptions($options);
    }

    /**
     * Initialisation du nom de la page
     */
    public function setPage($page)
    {
        $this->_page = $page;
    }

    /**
     * Conversion de la page en tableau associatif
     * @see Ccsd_Website_Navigation_Page::toArray()
     */
    public function toArray()
    {
        $array = parent::toArray();
        $array[self::PERMALIEN] = $this->getPermalien();
        return $array;
    }

    /**
     * Retourne le lien permanent
     * @return string
     */
    public function getPermalien()
    {
        return $this->_permalien;
    }

    /**
     * Initialisation du permalien
     */
    public function setPermalien($permalien)
    {
        if ($this->_permalien !== '' && $this->_permalien !== $permalien) {
            // A permalink saved in another format is kept as it is, a new one follows the format
            if (!self::isValidPermalien($permalien)) {
                AppRegistry::getMonoLogger()?->warning('Custom page permalink not changed: invalid format');
                return;
            }
            // Store previous permalien only on first change to preserve original DB lookup key
            if ($this->_previousPermalien === null) {
                $this->_previousPermalien = $this->_permalien;
            }
            // User changed the permalink, rename associated files if any
            $this->renamePage($this->_permalien, $permalien);
        }
        $this->_permalien = $permalien;
    }

    /**
     * Whether $permalien may be given to a page: lowercase letters without accent, digits and dashes,
     * starting with a letter or a digit, 100 characters at most
     */
    public static function isValidPermalien(mixed $permalien): bool
    {
        return is_string($permalien) && preg_match(self::PERMALIEN_FORMAT, $permalien) === 1;
    }

    /**
     * Get the previous permalien (before rename)
     * @return string|null
     */
    public function getPreviousPermalien(): ?string
    {
        return $this->_previousPermalien;
    }

    /**
     * Retourne l'action de la page (permaliend ans notre cas)
     * @see Ccsd_Website_Navigation_Page::getAction()
     */
    public function getAction()
    {
        return $this->getPermalien();
    }

    /**
     * Retour du formulaire e création de la page
     * @see Ccsd_Website_Navigation_Page::getForm()
     */
    public function getForm($pageidx)
    {
        parent::getForm($pageidx);
        $translator = Zend_Registry::get('Zend_Translate');
        if (!$this->_form->getElement(self::PERMALIEN)) {
            // Build description with reserved codes
            $reservedCodes = array_values(Episciences_Website_Navigation_Page_Predefined::getAllPermaliens());
            $description = $translator->translate('Codes réservés (non utilisables) :') . ' ' . implode(', ', $reservedCodes);

            $this->_form->addElement('text', self::PERMALIEN, [
                'required' => true,
                'label' => $translator->translate('Permalien'),
                'description' => $description,
                'value' => $this->getPermalien(),
                'belongsTo' => 'pages_' . $pageidx,
                'class' => 'permalien',
            ]);
        }
        $this->_form->getElement('labels')->setOptions(['class' => 'inputlangmulti permalien-src']);
        return $this->_form;
    }

    /**
     * Retourne les informations complémentaires spécifiques à la page
     * @see Ccsd_Website_Navigation_Page::getSuppParams()
     */
    public function getSuppParams()
    {
        $res = '';
        if ($this->_permalien != '') {
            $res = serialize([self::PERMALIEN => $this->_permalien]);
        }
        return $res;
    }

    /**
     * Whether $page is a bare file name stem with no path separators or parent segments.
     */
    public static function isSafePageCode(mixed $page): bool
    {
        return is_string($page)
            && $page !== ''
            && $page !== '.'
            && $page !== '..'
            && strpbrk($page, '/\\') === false
            && preg_match('/[\x00-\x1f\x7f]/', $page) !== 1
            && !str_contains($page, '..');
    }

    private static function isValidLanguageCode(mixed $lang): bool
    {
        return is_string($lang) && preg_match('/^[a-z]{2,3}(_[A-Z]{2})?\z/', $lang) === 1;
    }

    /**
     * Enregistrement du contenu d'une page
     * @param array $data
     */
    public function setContent($data, $locales = [])
    {
        if (!self::isSafePageCode($this->_page)) {
            AccessLog::denied(AccessLog::UNSAFE_PATH, 'page_file_path');
            return;
        }

        if (!is_array($locales)) {
            AccessLog::denied(AccessLog::UNSAFE_PATH, 'page_language_format');
            return;
        }

        foreach (array_merge(array_keys($data), array_keys($locales)) as $langCode) {
            if (!self::isValidLanguageCode($langCode)) {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'page_language_format');
                return;
            }
        }

        $pageDir = $this->getPageDirectory();
        if (!is_dir($pageDir)) {
            if (!mkdir($concurrentDirectory = $pageDir, 0777, true) && !is_dir($concurrentDirectory)) {
                throw new \RuntimeException(sprintf('Directory "%s" was not created', $concurrentDirectory));
            }
        }

        $directory = realpath($pageDir);
        if ($directory === false) {
            return;
        }

        foreach ($locales as $code => $lang) {
            $filepath = $this->resolvePagePath($code);
            if ($filepath !== null && file_exists($filepath)) {
                file_put_contents($filepath, "");
            }
        }

        $maxVersionsNb = self::MAX_OLD_VERSIONS;

        foreach ($data as $lang => $content) {
            $filepath = $this->resolvePagePath($lang);
            if ($filepath === null) {
                continue;
            }

            // Si une ancienne version de cette page existe déjà
            $existingContent = $this->getContent($lang);
            if ($existingContent) {
                similar_text((string)$content, $existingContent, $similarity);

                // Et qu'elle est différente de ce qu'on souhaite enregistrer
                if ($similarity < 100) {
                    // On renomme l'ancienne page
                    $newname = $directory . '/' . $this->_page . '.' . $lang . '.' . time() . '.html';
                    if (!is_link($newname)) {
                        rename($filepath, $newname);
                    }

                    $versions = $this->getPreviousVersions($lang);

                    // Si on a dépassé le nombre max de versions de la page, on supprime les plus anciennes
                    if (count($versions) > $maxVersionsNb) {
                        krsort($versions);
                        $remove = array_slice($versions, $maxVersionsNb);
                        foreach ($remove as $key => $file) {
                            $removePath = $directory . '/' . $file;
                            if (
                                is_file($removePath)
                                && !is_link($removePath)
                                && realpath($removePath) !== false
                                && dirname((string)realpath($removePath)) === $directory
                            ) {
                                unlink($removePath);
                            }
                            unset($versions[$key]);
                        }
                    }
                }
            }

            file_put_contents($filepath, $content);
        }
    }

    private function resolvePagePath(mixed $lang, mixed $page = '', bool $logUnsafe = true): ?string
    {
        $pageName = ($page === '' || $page === null) ? $this->_page : $page;
        if (!self::isSafePageCode($pageName) || !self::isValidLanguageCode($lang)) {
            if ($logUnsafe) {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'page_file_path');
            }
            return null;
        }

        $directory = realpath($this->getPageDirectory());
        if ($directory === false) {
            return null;
        }

        $candidate = $directory . '/' . $pageName . '.' . $lang . '.html';
        if (is_link($candidate)) {
            if ($logUnsafe) {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'page_file_path');
            }
            return null;
        }

        if (file_exists($candidate)) {
            $resolved = realpath($candidate);
            if ($resolved === false || dirname($resolved) !== $directory) {
                if ($logUnsafe) {
                    AccessLog::denied(AccessLog::UNSAFE_PATH, 'page_file_path');
                }
                return null;
            }
        }

        return $candidate;
    }

    protected function getPagePath($lang, $page = '')
    {
        if ($page == '') {
            $page = $this->_page;
        }
        return $this->getPageDirectory() . $page . '.' . $lang . '.html';
    }

    /**
     * Folder of the page files of the journal, ending with a slash
     */
    protected function getPageDirectory(): string
    {
        return REVIEW_PAGE_PATH;
    }

    /**
     * Retourne le contenu d'une page
     * @param string $lang
     * @return string
     */
    public function getContent($lang)
    {
        $filename = $this->resolvePagePath($lang);
        if ($filename !== null && file_exists($filename)) {
            $content = file_get_contents($filename);
            return is_string($content) ? $content : '';
        }
        return '';
    }

    public function getPreviousVersions($lang)
    {
        $versions = [];
        $directory = realpath($this->getPageDirectory());
        $targetPath = $this->resolvePagePath($lang, '', false);

        if ($directory === false || $targetPath === null) {
            return $versions;
        }

        // Parcours du répertoire
        if ($dir = opendir($directory)) {
            while (($file = readdir($dir)) !== false) {
                $details = $this->getDetails($file);
                if (!isset($details['timestamp'], $details['name'], $details['lang'], $details['extension'])) {
                    continue;
                }
                $filepath = $directory . '/' . $details['name'] . '.' . $details['lang'] . '.' . $details['extension'];
                // On cherche les fichiers qui portent le même nom (après suppression du timestamp) que celui qu'on souhaite enregistrer
                if ($filepath === $targetPath) {
                    $versions[$details['timestamp']] = $file;
                }
            }
            closedir($dir);
        }
        return $versions;
    }

    protected function getDetails($filename)
    {
        if (!is_string($filename) || $filename === '.' || $filename === '..') {
            return [];
        }

        $details = [];
        $parts = explode('.', $filename);
        if (count($parts) < 3) {
            return [];
        }

        $details['extension'] = array_pop($parts);
        if (is_numeric($parts[count($parts) - 1])) {
            $details['timestamp'] = array_pop($parts);
            $details['lang'] = array_pop($parts);
        } else {
            $details['lang'] = array_pop($parts);
        }
        $details['name'] = implode('.', $parts);
        return $details;
    }

    /**
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public function getContentForm()
    {
        $content = [];

        foreach ($this->_languages as $lang) {
            $content[$lang] = $this->getContent($lang);
        }

        $form = new Ccsd_Form();
        $form->setName("page_modification");
        $form->setMethod("post");
        $form->setAttrib("class", "form-horizontal");

        $form->addElement('MultiTextAreaLang', 'content', [
            'populate' => ['class' => 'Episciences_Tools', 'method' => 'getLanguages'],
            'value' => $content,
            'tiny' => true,
            'display' => Ccsd_Form_Element_MultiText::DISPLAY_SIMPLE
        ]);

        $form->getElement('content')->getDecorator('HtmlTag')->setOption('class', 'col-md-12');

        Episciences_Csrf_Helper::addSessionTokenElement($form);

        $form->setActions(true)->createSubmitButton('submit');

        return $form;
    }

    /**
     * @param $old
     * @param $new
     */
    public function renamePage($old, $new)
    {
        if (!self::isSafePageCode($old) || !self::isValidPermalien($new)) {
            return;
        }

        foreach ($this->_languages as $lang) {
            $filename = $this->resolvePagePath($lang, $old, false);
            $newFilename = $this->resolvePagePath($lang, $new, false);
            if ($filename !== null && $newFilename !== null && file_exists($filename)) {
                rename($filename, $newFilename);
            }
        }
    }
    /**
     * Load page data including visibility from pages table
     * Uses preloaded data if available to avoid N+1 queries
     * @return void
     */
    public function load(): void
    {
        parent::load();

        // Load visibility from pages table for Custom pages
        if (!empty($this->getPermalien())) {
            try {
                // Use preloaded page if available (avoids N+1 queries)
                $page = $this->_preloadedPage;

                // Fallback to DB query if not preloaded
                if ($page === null) {
                    $page = Episciences_Page_Manager::findByCodeAndPageCode(RVCODE, $this->getPermalien());
                }

                if ($page->getId() > 0) {
                    $visibility = $page->getVisibility(true); // deserialize to array
                    $legacyAcl = $this->getAcl(); // from navigation.json via parent::load()

                    // A restricted pages row overrides the ACL of navigation.json
                    if (!empty($visibility) && $visibility !== ['public']) {
                        $this->setAcl($visibility);
                    } elseif (!empty($legacyAcl)) {
                        // pages row not yet reconciled with the menu: keep the restriction
                        $this->setAcl($legacyAcl);
                    } else {
                        // Explicitly set to public (clears any ACL from navigation.json)
                        $this->setAcl([]);
                    }
                }
            } catch (Exception $e) {
                trigger_error('Failed to load visibility for page ' . $this->getPermalien() . ': ' . $e->getMessage(), E_USER_WARNING);
            }
        }
    }

}
