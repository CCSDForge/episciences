<?php

use Episciences\Upload\MimeTypePolicy;
use Episciences\Upload\PublicFileStore;
use Episciences\Upload\UploadChecker;

/**
 * Gestion du bandeau d'un site
 * @author yannick
 *
 */
class Ccsd_Website_Header
{
    /**
     * Table permettant de stocker une version de l'en-tête
     * @var string
     */
    const TABLE = 'WEBSITE_HEADER';

    /**
     * Type de logo (image)
     */
    const LOGO_IMG = 'img';

    /**
     * Définition des champs du formulaire de création d'un logo
     * @var string
     */
    const FORM_INI = 'Ccsd/Website/Form/configs/header-logo.ini';

    /**
     * Alignments offered by the form (the first one is the fallback)
     */
    private const ALIGNMENTS = ['left', 'center', 'right'];

    /**
     * Fields of a logo stored in the table (the site identifier is set by save())
     */
    private const array STORED_FIELDS = [
        'type', 'img', 'img_width', 'img_height', 'img_href', 'img_alt',
        'text', 'text_class', 'text_style', 'align',
    ];

    /**
     * Files accepted as logo images: extension => content types
     */
    private const array IMAGE_MIME_TYPES = [
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
    ];

    /**
     * Inline tags allowed in the labels, without attribute (in addition to line breaks)
     */
    private const INLINE_TAGS = ['b', 'strong', 'i', 'em'];

    /**
     * CSS properties allowed in the style of a label: typography only, so that a label
     * cannot be positioned over the page nor load a remote resource
     */
    private const STYLE_PROPERTIES = [
        'color', 'font', 'font-family', 'font-size', 'font-style', 'font-variant', 'font-weight',
        'letter-spacing', 'line-height', 'text-align', 'text-decoration', 'text-shadow',
        'text-transform', 'vertical-align', 'white-space', 'word-spacing',
    ];

    /**
     * Tableau des logos de l'en-tête du site
     * @var array
     */
    public $_logos = array();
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
     * Formulaire de création d'un logo
     */
    protected $_form = null;
    /**
     * Répertoire public (stockage des images, css, ...)
     * @var string
     */
    protected $_publicDir = '';
    /**
     * Base URL de l'espace publique
     * @var string
     */
    protected $_publicUrl = '';
    /**
     * Repertoire de stockage du layout
     * @var String
     */
    protected $_layoutDir = '';
    /**
     * Repertoire des fichiers de langue
     * @var String
     */
    protected string $_langDir = '';
    /**
     * Langues de l'interface
     * @var array
     */
    protected $_languages = array();

    /**
     * Constructeur
     * @param int $sid identifiant du site
     * @param string $publicDir Répertoire de stockage public
     * @param string $publicUrl Base url du répertoire public
     * @param string $layoutDir Répertoire pour créer le fichier de cache
     */
    public function __construct($sid, $publicDir = '', $publicUrl = '', $layoutDir = '', $langDir = '')
    {
        $this->_sid = $sid;
        $this->_publicDir = $publicDir;
        $this->_publicUrl = $publicUrl;
        $this->_layoutDir = $layoutDir;
        $this->_langDir = $langDir;
    }

    /**
     * Récupération du formulaire d'ajout d'un log
     */
    public function getForms($load = true)
    {
        if ($load) {
            $this->load();
        }
        $forms = array();
        $config = new Zend_Config_Ini(self::FORM_INI);
        foreach ($this->getLogos() as $i => $logo) {
            $forms[$i] = $this->getLogoForm($i, $config);
            $data = array_merge($logo, array('img_tmp' => isset($logo['img']) ? $logo['img'] : ''));
            $forms[$i]->populate($data);
        }
        return $forms;
    }

    /**
     * Récupération en base des données pour un site
     */
    public function load()
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $query = $db->select()
            ->from(self::TABLE)
            ->where($this->_fieldSID . ' = ?', $this->_sid)
            ->order('LOGOID ASC');

        $this->_logos = array();
        foreach ($db->fetchAll($query) as $i => $row) {
            foreach ($row as $key => $value) {
                $key = strtolower($key);
                if ($key == 'text') {
                    $value = unserialize($value, ['allowed_classes' => false]);
                }
                $this->_logos['logo_' . $i][$key] = $value;
            }
        }
    }

    /**
     * Retourne le tableau des logos de l'en-tête
     * @return array
     */
    public function getLogos()
    {
        if (count($this->_logos) == 0) {
            $this->load();
        }
        return $this->_logos;
    }

    /**
     * Retourne le formulaire d'ajout d'un logo
     * @return Ccsd_Form
     */
    public function getLogoForm($id, $config = null)
    {
        if ($config == null) {
            $config = new Zend_Config_Ini(self::FORM_INI);
        }
        $form = new Ccsd_Form();
        $form->setConfig($config->form);
        foreach ($form->getElements() as $element) {
            $form->getElement($element->getName())->setOptions(array('belongsTo' => $id));
        }
        $form->removeDecorator('Form');
        $form->getElement('text')->setLanguages($this->_languages);

        return $form;
    }

    public function setLanguages($languages)
    {
        $this->_languages = $languages;
    }

    public function isValid($params, $files)
    {
        $errors = array();
        foreach ($params as $logoid => $logo) {
            if (is_array($logo)) {
                if (isset($logo['type'])) {
                    if ($logo['type'] == self::LOGO_IMG) {
                        //Logo de type image
                        if (!($logo['img_tmp'] != '' || (isset($files[$logoid]['name']['img']) && $files[$logoid]['name']['img'] != ''))) {
                            $errors[$logoid] = 'img';
                        } elseif (!self::isUploadedImageValid($files[$logoid] ?? null)) {
                            $errors[$logoid] = 'img';
                        }
                    } else {
                        //Logo de type texte
                        $complete = true;
                        foreach ($this->_languages as $lang) {
                            if (!is_string($logo['text'][$lang] ?? null) || trim($logo['text'][$lang]) === '') {
                                $complete = false;
                            }
                        }
                        if (!$complete) {
                            $errors[$logoid] = 'text';
                        }
                    }
                }
            }
        }
        return count($errors) == 0 ? true : $errors;
    }

    /**
     * A logo file, when one is sent, is an image that can be served to the public.
     *
     * @param mixed $file the entry of the logo in the uploaded files
     */
    private static function isUploadedImageValid(mixed $file): bool
    {
        $name = is_array($file) ? ($file['name']['img'] ?? '') : '';
        if (!is_string($name) || $name === '') {
            return true;
        }

        // Own policy: the journal upload settings do not list every image format accepted as a logo
        $error = UploadChecker::firstError(
            (string)($file['tmp_name']['img'] ?? ''),
            $name,
            (int)($file['error']['img'] ?? UPLOAD_ERR_OK),
            new MimeTypePolicy(self::IMAGE_MIME_TYPES)
        );

        return $error === null;
    }

    /**
     * Enregistrement du nouvel en-tête
     * @param array $params
     * @param array $files
     */
    public function save($params, $files)
    {
        if (count($params) > 0) {
            $this->setHeader($params, $files);
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        //1- Suppression des anciennes valeurs
        $db->delete(self::TABLE, $this->_fieldSID . ' = ' . $this->_sid);
        //2- Enregistrement des nouvelles valeurs
        foreach ($this->_logos as $logoid => $logo) {
            $data = [];
            foreach (array_intersect_key($logo, array_flip(self::STORED_FIELDS)) as $k => $v) {
                if ($k == 'text') {
                    $v = serialize($v);
                }
                $data[strtoupper($k)] = $v;
            }
            $data[$this->_fieldSID] = $this->_sid;
            $db->insert(self::TABLE, $data);

            if (!is_dir($this->_publicDir)) {
                mkdir($this->_publicDir, 0777, true);
            }
            // Only the file of an image logo is stored, under the name set by setHeader()
            $isImageLogo = ($logo['type'] ?? null) === self::LOGO_IMG && ($files[$logoid]['name']['img'] ?? '') !== '';
            if ($isImageLogo && isset($logo['img']) && isset($files[$logoid]['tmp_name']['img']) && is_file($files[$logoid]['tmp_name']['img'])) {
                PublicFileStore::move($files[$logoid]['tmp_name']['img'], $this->_publicDir . $logo['img']);
            }
        }
        $this->createHeader();
    }

    /**
     * Initialisation de l'objet en focntion de la soumission d'un formulaire
     * @param array $params liste des nouveaux logos d'un site
     * @param array $files tableau d'images (si logo de type image)
     */
    public function setHeader($params, $files)
    {
        foreach ($params as $logoid => $logo) {
            if (is_array($logo)) {
                foreach ($logo as $key => $value) {
                    if (!isset($this->_logos[$logoid])) {
                        $this->_logos[$logoid] = array();
                    }
                    if ($key == 'img_tmp') {
                        $key = 'img';
                    } elseif ($key == 'text' && is_array($value)) {
                        foreach ($value as $k => $v) {
                            if (!is_string($v) || trim($v) === '') {
                                unset($value[$k]);
                            }
                        }
                    }
                    $this->_logos[$logoid][$key] = $value;
                }
            }
        }

        foreach ($this->_logos as $logoid => $logo) {
            //Logo image
            if (isset($logo['type']) && $logo['type'] == self::LOGO_IMG && isset($files[$logoid]['name']['img']) && $files[$logoid]['name']['img'] != '') {
                $this->_logos[$logoid]['img'] = PublicFileStore::uniqueSanitizedName(PublicFileStore::storedName((string)$files[$logoid]['name']['img']), (string)$this->_publicDir);
            }
        }

    }

    /**
     * Escape a value for HTML text and attribute contexts
     */
    private static function esc(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Escape a label: entities already typed by the user are kept as is, and line breaks
     * and the inline tags of INLINE_TAGS stay allowed, without any attribute
     */
    private static function escText(mixed $value): string
    {
        $escaped = htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', false);
        $parts = preg_split(
            '#(&lt;br\s*/?&gt;|&lt;/?(?:' . implode('|', self::INLINE_TAGS) . ')&gt;)#i',
            $escaped,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );
        if ($parts === false) {
            return $escaped;
        }

        // Keep the tags balanced: a tag left open would also apply to the rest of the page
        $html = '';
        $open = [];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $html .= $part;
                continue;
            }
            preg_match('#^&lt;(/?)([a-z]+)#i', $part, $matches);
            [, $closing, $tag] = $matches;
            $tag = strtolower($tag);
            if ($tag === 'br') {
                $html .= '<br>';
            } elseif ($closing === '') {
                $html .= '<' . $tag . '>';
                $open[] = $tag;
            } elseif (($pos = array_search($tag, $open, true)) !== false) {
                // Closing a tag also closes the ones opened inside it
                foreach (array_reverse(array_splice($open, $pos)) as $closed) {
                    $html .= '</' . $closed . '>';
                }
            }
        }
        foreach (array_reverse($open) as $closed) {
            $html .= '</' . $closed . '>';
        }

        return $html;
    }

    /**
     * Keep the declarations of a style whose property is in STYLE_PROPERTIES and whose value
     * has no function other than a color one (no url(), expression(), var(), ...)
     */
    private static function safeStyle(mixed $value): string
    {
        $style = '';
        foreach (explode(';', (string)$value) as $declaration) {
            [$property, $propertyValue] = array_map('trim', explode(':', $declaration, 2)) + [1 => ''];
            $property = strtolower($property);
            $plainValue = preg_replace('#\b(?:rgba?|hsla?)\([\d\s.,%/]*\)#i', '', $propertyValue) ?? '(';
            if (
                $propertyValue !== ''
                && in_array($property, self::STYLE_PROPERTIES, true)
                && preg_match('#^[\#\w\s.,%\'"+!-]*$#', $plainValue)
            ) {
                $style .= $property . ':' . $propertyValue . ';';
            }
        }

        return self::esc($style);
    }

    /**
     * Keep the valid CSS class names only
     */
    private static function safeClass(mixed $value): string
    {
        $classes = preg_split('/\s+/', trim((string)$value)) ?: [];
        $classes = array_filter($classes, static fn(string $class): bool => (bool)preg_match('/^-?[_a-zA-Z][\w-]*$/', $class));

        return implode(' ', $classes);
    }

    /**
     * Restrict the alignment to the values offered by the form
     */
    private static function safeAlign(mixed $value): string
    {
        $value = (string)$value;
        return in_array($value, self::ALIGNMENTS, true) ? $value : self::ALIGNMENTS[0];
    }

    /**
     * Escape a link target, dropping any scheme other than http(s), mailto and tel
     */
    private static function safeHref(mixed $value): string
    {
        $value = (string)$value;
        // Browsers ignore whitespace and control characters inside a URL, so inspect the scheme without them
        $normalized = preg_replace('/[\x00-\x20\x7f]+/', '', $value) ?? '';
        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $normalized) && !preg_match('/^(https?|mailto|tel):/i', $normalized)) {
            return '';
        }
        return self::esc($value);
    }

    /**
     * Création du fichier en-tête en HTML
     */
    public function createHeader()
    {
        foreach ($this->_languages as $lang) {
            if (!is_dir($this->_layoutDir)) {
                mkdir($this->_layoutDir, 0777, true);
            }

            file_put_contents($this->_layoutDir . 'header.' . $lang . '.html', $this->renderHeader($lang));
        }

    }

    /**
     * Build the HTML of the header for one language
     */
    public function renderHeader(string $lang): string
    {
        $content = "<table width=\"100%\" cellpadding=\"0\" style=\"position:relative;\">\n<tr>\n";
        foreach ($this->_logos as $logo) {
            $content .= "<td align=\"" . self::safeAlign($logo['align'] ?? '') . "\">";
            if ($logo['type'] == self::LOGO_IMG) {
                $hasHref = ($logo['img_href'] ?? '') !== '';
                if ($hasHref) {
                    $content .= "<a href=\"" . self::safeHref($logo['img_href']) . "\" border=\"0\" target=\"_self\">";
                }
                if (substr($logo['img'], 0, 4) != "/img") {
                    $logo['img'] = $this->_publicUrl . $logo['img'];
                }

                $content .= "<img src=\"" . self::esc($logo['img']) . "\"";
                if (($logo['img_width'] ?? '') != "") {
                    $content .= " width=\"" . self::esc($logo['img_width']) . "\"";
                }
                if (($logo['img_height'] ?? '') != "") {
                    $content .= " height=\"" . self::esc($logo['img_height']) . "\"";
                }
                $alt = (string)($logo['img_alt'] ?? '');
                if ($alt === '' && $hasHref && defined('RVNAME') && RVNAME !== '') {
                    $alt = (string)RVNAME;
                }
                $content .= " alt=\"" . self::esc($alt) . "\"";
                $content .= " />";
                if ($hasHref) {
                    $content .= "</a>";
                }
            } else {
                $content .= "<span";
                $class = self::safeClass($logo['text_class'] ?? '');
                if ($class !== "") {
                    $content .= " class=\"" . $class . "\"";
                }
                $style = self::safeStyle($logo['text_style'] ?? '');
                if ($style !== "") {
                    $content .= " style=\"" . $style . "\"";
                }
                $content .= ">" . self::escText($logo['text'][$lang] ?? '') . "</span>";
            }
            $content .= "</td>\n";
        }
        $content .= "</tr>\n</table>\n";

        return $content;
    }
}
