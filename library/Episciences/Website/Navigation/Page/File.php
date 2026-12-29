<?php

use Episciences\Upload\PublicFileStore;
use Episciences\Upload\UploadChecker;
use Episciences\Website\NavigationUrl;

/**
 * Lien exterieur
 * @author yannick
 *
 */
class Episciences_Website_Navigation_Page_File extends Episciences_Website_Navigation_Page
{
    /**
     * Page multiple
     * @var boolean
     */
    protected $_multiple = true;

    /**
     * Lien vers le fichier
     * @var string
     */
    protected $_src = '';

    /**
     * Cible du lien
     * @var string
     */
    protected $_target = '';

    /**
     * Reason why the file sent with the form was refused, displayed on the 'src' element
     * @var string|null
     */
    protected ?string $_uploadError = null;


    /**
     * intialisation des options de la page
     * @see Ccsd_Website_Navigation_Page::setOptions($options)
     */
    public function setOptions($options = [])
    {
        foreach ($options as $option => $value) {
            $option = strtolower($option);
            switch ($option) {
                case 'src'   :
                    $this->setSrc($value);
                    break;

                case 'target'   :
                    $this->setTarget($value);
                    break;
            }
        }
        parent::setOptions($options);
    }

    /**
     * Retourne le controller de la page (lien exterieur, pas de controller)
     * @see Ccsd_Website_Navigation_Page::getController()
     */
    public function getController()
    {
        return '';
    }

    /**
     * Retourne l'action de la page (lien vers fichier)
     * @see Ccsd_Website_Navigation_Page::getController()
     */
    public function getAction()
    {
        return REVIEW_URL . $this->getSrc();
    }

    /**
     * Récupération du lien de la page
     * @return string
     */
    public function getSrc()
    {
        return $this->_src;
    }

    /**
     * Initialisation du lien de le fichier
     * @param string $src
     */
    public function setSrc($src)
    {
        if ($src != '') {
            $this->_src = $src;
        }
    }

    /**
     * Conversion de la page en tableau associatif
     * @see Ccsd_Website_Navigation_Page::toArray()
     */
    public function toArray()
    {
        $array = parent::toArray();
        $array['target'] = $this->getTarget();
        return $array;
    }

    /**
     * Récupération de la cible de la page
     * @return string
     */
    public function getTarget()
    {
        return $this->_target;
    }

    /**
     * Initialisation de la cible de la page
     * @param string $link
     */
    public function setTarget($target)
    {
        $this->_target = NavigationUrl::sanitizeTarget($target, '');
    }

    /**
     * Checks the file sent through the form of a page ($_FILES['pages_<id>']).
     *
     * @param array<string, array<string, mixed>>|null $uploads entry of $_FILES for the page
     * @return string|null message for the user, null if the file is acceptable or if no file was sent
     */
    public static function validateUpload(?array $uploads): ?string
    {
        $uploadError = (int)($uploads['error']['src'] ?? UPLOAD_ERR_NO_FILE);

        if ($uploadError === UPLOAD_ERR_NO_FILE) {
            // Nothing sent: the current file is kept
            return null;
        }

        return UploadChecker::firstPublicFileError(
            (string)($uploads['tmp_name']['src'] ?? ''),
            self::uploadedName($uploads),
            $uploadError
        );
    }

    /**
     * Name of the file sent through the form of a page, the one checked by validateUpload()
     *
     * @param array<string, mixed>|null $uploads entry of $_FILES for the page
     * @return string empty if no file was sent
     */
    public static function uploadedName(?array $uploads): string
    {
        $name = $uploads['name']['src'] ?? '';

        return is_string($name) ? $name : '';
    }

    public function setUploadError(?string $uploadError): self
    {
        $this->_uploadError = $uploadError;
        return $this;
    }

    /**
     * Enregistrement des fichiers
     */
    public function saveFile()
    {
        //C'est pas super propre mais bon...
        if ($this->getSrc() != '') {
            $uploads = $_FILES['pages_' . $this->getPageId()] ?? null;

            // Whatever the caller checked, a file whose content was not validated is never stored
            if (self::validateUpload($uploads) !== null) {
                return;
            }

            $temporaryFile = $uploads['tmp_name']['src'] ?? '';
            if (is_file($temporaryFile)) {
                $this->setSrc(Ccsd_Tools::getNewFileName(PublicFileStore::storedName(self::uploadedName($uploads)), REVIEW_PATH . 'public/'));
                PublicFileStore::move($temporaryFile, REVIEW_PATH . 'public/' . $this->getSrc());
            }
        }
    }


    /**
     * Retour du formulaire de création de la page
     * @see Ccsd_Website_Navigation_Page::getForm()
     */
    public function getForm($pageidx)
    {
        parent::getForm($pageidx);
        // The form is rebuilt each time it is requested, so the error of a refused file is added here
        $this->_form->addElement('file', 'src',
            ['required' => true,
                'label' => 'Lien',
                'value' => $this->getSrc(),
                'belongsTo' => 'pages_' . $pageidx]);
        if ($this->_uploadError !== null) {
            $this->_form->getElement('src')->addError($this->_uploadError);
        }
        $this->_form->addElement('select', 'target',
            ['required' => true,
                'label' => 'Cible', 'value' => $this->getTarget(),
                'belongsTo' => 'pages_' . $pageidx,
                'multioptions' => [
                    '_self' => 'Page courante (_self)',
                    '_blank' => 'Nouvelle page (_blank)']]);
        return $this->_form;
    }

    /**
     * Retourne les informations complémentaires spécifiques à la page
     * @see Ccsd_Website_Navigation_Page::getSuppParams()
     */
    public function getSuppParams()
    {
        return serialize(['src' => $this->getSrc(), 'target' => $this->getTarget()]);
    }
}
