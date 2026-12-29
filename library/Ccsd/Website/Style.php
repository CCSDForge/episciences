<?php

use Episciences\Security\AccessLog;
use Episciences\Upload\MimeTypePolicy;
use Episciences\Upload\PublicFileStore;
use Episciences\Upload\UploadChecker;

/**
 * Gestion de l'apparence d'un site
 * @author yannick
 *
 */
class Ccsd_Website_Style
{
    /**
     * Extensions accepted for uploaded background images
     */
    private const array IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp'];
    /**
     * Types d'orientation du menu du site
     */
    const ORIENTATION_V = 'vertical'; //SUPP
    const ORIENTATION_H = 'horizontal'; //SUPP

    const MENU_LIST = 'list';
    const MENU_TABS = 'tabs';
    const MENU_ACCORDION = 'accordion';
    const MENU_SLIDER = 'slider';


    /**
     * Types de personnalisation
     */
    const TYPE_TPL = 'template';
    const TYPE_FORM = 'simple';
    const TYPE_CSS = 'css';

    /**
     * Formulaire de configuration du style du site
     * @var string
     */
    const FORM_INI = __DIR__ . '/Form/configs/style.ini';

    /**
     * Nom du template du fichier CSS
     * @var string
     */
    const CSS_FILENAME = 'style.css';

    /**
     * Table de stockage des
     * @const string
     */
    const TABLE = 'WEBSITE_STYLES';

    /**
     * Nom du champ correspondant à l'identifiant d'un site
     * @var string
     */
    protected $_fieldSID = 'SID';

    /**
     * Identifiant du site
     * @var int
     */
    protected $_sid = 0;

    /**
     * Formulaire de personnalisation des styles
     * @var Ccsd_Form
     */
    protected $_form = null;

    /**
     * Lien vers le template CSS
     * @var string
     */
    protected $_templateFile = '';

    /**
     * Liste des styles définis pour le site
     * @var array
     */
    protected $_tags = [];

    /**
     * Répertoire d'enregistrement du fichier CSS
     * @var string
     */
    protected $_dirname = '';

    /**
     * Base URL pour l'accès aux ressources publiques
     * @var string
     */
    protected $_publicUrl = '';

    /**
     * Base URL pour l'accès au répertoire des templates prédéfinis
     * @var string
     */
    protected $_tplUrl = '';

    public function __construct($sid, $dirname = '', $publicUrl = '')
    {
        $this->_sid = $sid;
        $this->_dirname = $dirname;
        $this->_publicUrl = $publicUrl;
        $this->_templateFile = __DIR__ . '/Style/' . self::CSS_FILENAME;
        $this->initForm();
    }

    public function initForm()
    {
        $config = new Zend_Config_Ini(self::FORM_INI);
        $this->_form = new Ccsd_Form();
        $this->_form->setConfig($config->form);
        $this->_form->setActions(true)->createSubmitButton();
    }

    /**
     * Récupération de l'orientation du menu du site
     * @return string
     */
    public function getNavigationOrientation()
    {
        if (count($this->_tags) == 0) {
            $this->load();
        }
        if (!isset($this->_tags['navigation']) || ($this->_tags['navigation'] != self::MENU_LIST && $this->_tags['navigation'] != self::MENU_TABS && $this->_tags['navigation'] != self::MENU_SLIDER && $this->_tags['navigation'] != self::MENU_ACCORDION)) {
            $this->_tags['navigation'] = self::MENU_TABS;
        }
        return $this->_tags['navigation'];
    }

    /**
     * Chargement des styles stockés en base
     */
    public function load()
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $query = $db->select()
            ->from(self::TABLE)
            ->where($this->_fieldSID . ' = ?', (int)$this->_sid);

        foreach ($db->fetchAll($query) as $row) {
            $this->_tags[$row['SETTING']] = $row['VALUE'];
        }
    }

    public function displayBreadCrumbs()
    {
        if (count($this->_tags) == 0) {
            $this->load();
        }
        return isset($this->_tags['breadcrumbs']) && $this->_tags['breadcrumbs'] === 'yes';
    }

    /**
     * Récupération de la largeur du site (fluide, fixe)
     * @return string
     */
    public function getContainerClass()
    {
        if (count($this->_tags) == 0) {
            $this->load();
        }
        if (isset($this->_tags['container_width']) && $this->_tags['container_width'] === 'fluid') {
            return '-fluid';
        }
        return '';
    }

    /**
     * Population du formulaire avec les styles du site
     */
    public function populate()
    {
        $data = $this->getStyles();
        //Récupération de la feuille de style CSS
        $data['css'] = $this->getCss();
        $this->_form->populate($data);
    }

    /**
     * Récupération des différents styles
     */
    public function getStyles()
    {
        if (count($this->_tags) == 0) {
            $this->load();
        }
        return $this->_tags;
    }

    /**
     * Récupération de la feuille de styles pour un site
     */
    public function getcss()
    {
        if (is_file($this->_dirname . self::CSS_FILENAME)) {
            $content = file_get_contents($this->_dirname . self::CSS_FILENAME);
        } else {
            $this->_templateFile = __DIR__ . '/Style/' . self::CSS_FILENAME;
            $content = file_get_contents($this->_templateFile);
        }
        return $content;
    }

    /**
     * Validates the background image file upload before saving style settings.
     */
    public static function validateBackgroundImageUpload(mixed $upload): ?string
    {
        if (!is_array($upload)) {
            return null;
        }

        if (
            is_array($upload['name'] ?? null)
            || is_array($upload['tmp_name'] ?? null)
            || is_array($upload['error'] ?? null)
            || is_array($upload['size'] ?? null)
        ) {
            return 'Format de fichier non pris en charge.';
        }

        $uploadError = is_int($upload['error'] ?? null) || is_string($upload['error'] ?? null)
            ? (int)$upload['error']
            : UPLOAD_ERR_NO_FILE;
        $name = is_string($upload['name'] ?? null) ? $upload['name'] : '';
        $tmpName = is_string($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : '';

        if ($uploadError === UPLOAD_ERR_NO_FILE && $name === '') {
            return null;
        }

        $error = UploadChecker::firstPublicFileError($tmpName, $name, $uploadError);
        if ($error !== null) {
            return $error;
        }

        if (!in_array(MimeTypePolicy::extensionOf($name), self::IMAGE_EXTENSIONS, true)) {
            return 'Format de fichier non pris en charge.';
        }

        return null;
    }

    private static function isStoredImageFileValid(string $sourcePath, string $originalName): bool
    {
        return UploadChecker::firstPublicFileError($sourcePath, $originalName) === null
            && in_array(MimeTypePolicy::extensionOf($originalName), self::IMAGE_EXTENSIONS, true);
    }

    /**
     * Refuses the whole save only for a new upload that is not a single valid image.
     * A stored image name that is no longer allowed is dropped by save(), not refused here,
     * so that the other style settings can still be saved.
     */
    private function validatePendingImageSettings(): bool
    {
        foreach ($this->_tags as $tag => $value) {
            if ($tag == 'css' || $value == '') {
                continue;
            }

            $element = $this->getForm()->getElement($tag);
            if ($element === null || !method_exists($element, 'getFileName')) {
                continue;
            }

            $fileName = $element->getFileName();
            if (is_array($fileName) && $fileName !== []) {
                // zf1 returns [] when nothing was uploaded; several files mean a forged request.
                foreach ($fileName as $candidate) {
                    if (is_string($candidate) && is_file($candidate)) {
                        @unlink($candidate);
                    }
                }
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'style_image_not_allowed');
                return false;
            }
            if (is_string($fileName) && is_file($fileName)) {
                $originalName = is_string($value) ? $value : basename($fileName);
                if (!self::isStoredImageFileValid($fileName, $originalName)) {
                    AccessLog::denied(AccessLog::UNSAFE_PATH, 'style_image_not_allowed');
                    @unlink($fileName);
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Enregistrement des styles
     * @param array $params
     * @return bool false when the settings were refused and nothing was saved
     */
    public function save($params = []): bool
    {
        if (count($params) > 0) {
            $this->setStyles($params);
        }

        if (!$this->validatePendingImageSettings()) {
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        //1- Suppression des anciennes valeurs
        $db->delete(self::TABLE, $this->_fieldSID . ' = ' . (int)$this->_sid);
        //2- Enregistrement des nouvelles valeurs
        foreach ($this->_tags as $tag => $value) {
            if ($tag == 'css' || $value == '') {
                continue;
            }

            $element = $this->getForm()->getElement($tag);
            $hasUploadedFile = $element !== null
                && ($element->getType() == 'Zend_Form_Element_File' || $element->getType() == 'Ccsd_Form_Element_File')
                && method_exists($element, 'getFileName')
                && is_string($element->getFileName())
                && is_file($element->getFileName());

            if ($hasUploadedFile) {
                /** @var Zend_Form_Element_File $element */
                $sourcePath = (string)$element->getFileName();
                $originalName = is_string($value) ? $value : basename($sourcePath);
                if (!self::isStoredImageFileValid($sourcePath, $originalName)) {
                    AccessLog::denied(AccessLog::UNSAFE_PATH, 'style_image_not_allowed');
                    @unlink($sourcePath);
                    unset($this->_tags[$tag]);
                    continue;
                }

                if ($this->_dirname !== '') {
                    if (!is_dir($this->_dirname) && !mkdir($concurrentDirectory = $this->_dirname, 0777, true) && !is_dir($concurrentDirectory)) {
                        throw new \RuntimeException(sprintf('Directory "%s" was not created', $concurrentDirectory));
                    }
                    $storedName = PublicFileStore::uniqueSanitizedName(PublicFileStore::storedName($originalName), $this->_dirname);
                    $value = $storedName;
                    $this->_tags[$tag] = $storedName;
                    PublicFileStore::move($sourcePath, rtrim($this->_dirname, '/') . '/' . $storedName);
                }
            } elseif ($tag === 'bg_img_file' && !self::isAllowedStoredImageName($value)) {
                // Stored name not allowed (path, other extension): drop this setting only.
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'style_image_not_allowed');
                unset($this->_tags[$tag]);
                continue;
            }

            $db->insert(self::TABLE, [$this->_fieldSID => $this->_sid, 'SETTING' => $tag, 'VALUE' => $value]);
        }
        $this->saveCss();

        return true;
    }

    private static function isAllowedStoredImageName(mixed $value): bool
    {
        return is_string($value)
            && basename($value) === $value
            && in_array(MimeTypePolicy::extensionOf($value), self::IMAGE_EXTENSIONS, true);
    }

    /**
     * Initialisation des styles du site
     * @param array $params
     */
    public function setStyles($params)
    {
        foreach ($params as $key => $value) {
            if (in_array($key, ['module', 'action', 'controller', 'MAX_FILE_SIZE', 'save', 'csrf_token'])) {
                continue;
            }
            $this->_tags[$key] = $value;
        }
        //Cas particulier de l'image de fond
        if (isset($this->_tags['bg_img']) && !isset($this->_tags['bg_img_file'])) {
            if ($this->_tags['bg_img']) {
                //Conservation de l'image de fond
                $this->_tags['bg_img_file'] = $this->getStyle('bg_img_file');
            }
        }
    }

    /**
     * Récupération d'un style en particulier
     * @param string $setting
     * @return string
     */
    public function getStyle($setting)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()
            ->from(self::TABLE, 'VALUE')
            ->where('SETTING = ?', $setting)
            ->where($this->_fieldSID . ' = ?', $this->_sid);

        return $db->fetchOne($sql);
    }

    /**
     * Récupération du formulaire de personnalisation des styles
     * @return Ccsd_Form
     */
    public function getForm()
    {
        if ($this->_form == null) {
            $this->initForm();
        }
        return $this->_form;
    }

    /**
     * Création du fichier CSS
     * Enregistrement de la nouvelle feuille de style dans le répertoire $_dirname
     */
    public function saveCss()
    {
        if (isset($this->_tags['type']) && $this->_tags['type'] == self::TYPE_CSS) {
            //Edition direct de la feuille de styles
            $data = isset($this->_tags['css']) ? $this->_tags['css'] : '';
        } else {
            //Edition à partir du formulaire
            $this->_templateFile = __DIR__ . '/Style/' . self::CSS_FILENAME;
            $data = file_get_contents($this->_templateFile);
            foreach ($this->_tags as $tag => $value) {
                if ($tag === 'bg_img_file') {
                    $value = $this->_publicUrl . $value;
                }
                if (($tag === 'bg_img') && ($value == '0')) {
                    // On supprime la ligne complete de background-image
                    $data = preg_replace('/background-image:.*/', '', $data);
                }
                $data = str_replace('%' . $tag . '%', $value, $data);
            }
        }

        if ($this->_dirname != '') {
            if (!is_dir($this->_dirname)) {
                if (!mkdir($concurrentDirectory = $this->_dirname, 0777, true) && !is_dir($concurrentDirectory)) {
                    throw new \RuntimeException(sprintf('Directory "%s" was not created', $concurrentDirectory));
                }
            }

            file_put_contents($this->_dirname . self::CSS_FILENAME, $data);
        }
    }

    /**
     * Retourne le lien vers le fichier CSS du site
     */
    public function getCssFile()
    {
        if (count($this->_tags) == 0) {
            $this->load();
        }
        $cssFile = false;
        if (isset($this->_tags['type'])) {
            if ($this->_tags['type'] == self::TYPE_TPL && isset($this->_tags['template'])) {
                $cssFile = $this->_tplUrl . $this->_tags['template'] . '.css';
            } else if (is_file($this->_dirname . 'style.css')) {
                $cssFile = '/public/style.css?' . filemtime($this->_dirname . 'style.css');
            }
        }
        return $cssFile;
    }
}