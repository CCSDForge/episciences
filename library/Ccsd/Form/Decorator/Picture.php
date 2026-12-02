<?php

class Ccsd_Form_Decorator_Picture extends Zend_Form_Decorator_Abstract
{
    protected $_uid;
    protected $_uuid;

    public function setUID($uid)
    {
        $this->_uid = $uid;
        return $this;
    }

    public function getUID()
    {
        $uid = $this->getOption('uid');

        if (isset($uid)) {
            $this->setUID($uid);
        }

        return $this->_uid ?? Ccsd_Auth::getUid();
    }

    /**
     * Render a form image
     *
     * @param string $content
     * @return string
     */
    public function render($content)
    {
        $element = $this->getElement();

        if (null === $element->getView()) {
            return $content;
        }

        $placement = $this->getPlacement();
        $originalIdentity = Episciences_Auth::getOriginalIdentity();
        $hasPhoto = Ccsd_User_Models_User::hasPhoto($this->getUID());

        if (!$hasPhoto) {
            if ($originalIdentity && $originalIdentity->getUid() !== $this->getUID()) {
                $target = new Episciences_User();
                $target->find((int)$this->getUID());
                $screenName = (string)$target->getScreenName();
            } else {
                $screenName = Episciences_Auth::isLogged() ? (string)Episciences_Auth::getScreenName() : '';
            }

            if ($screenName === '') {
                return $content;
            }

            $initialsUrl = '/user/photo/name/' . urlencode($screenName)
                . '/size/' . Ccsd_User_Models_User::IMG_NAME_INITIALS
                . '?v=' . Episciences_Auth::getPhotoVersion();
            $image = "<div class='col-md-3' style='padding-left: 0px;'>"
                . '<img src="' . htmlspecialchars($initialsUrl, ENT_QUOTES, 'UTF-8') . '" class="user-photo-normal img-responsive" alt=""/>'
                . '</div>';

            return $placement === self::PREPEND ? $image . $content : $content . $image;
        }

        $image = "<div class='col-md-3' style='padding-left: 0px;'>";
        $image .= '<img src="/user/photo/';

        if ($originalIdentity && $originalIdentity->getUid() !== $this->getUID()) {
            // Photo of the account being edited: addressed by its UUID, never by its sequential UID
            $target = new Episciences_User();
            $target->find((int)$this->getUID());
            $uuid = $target->getUuid();
            if (!\Episciences\User\ProfileAccessPolicy::isWellFormedUuid($uuid)) {
                // Without it, user/photo would answer the photo of the logged-in user
                return $content;
            }
            $image .= 'uuid/' . rawurlencode(strtolower((string)$uuid));
        }

        $image .= '/size/large?v=' . Episciences_Auth::getPhotoVersion() . '" class="user-photo-normal img-responsive" alt=""/>';
        $image .= "<br>";
        $image .= "<a id='delete-photo' role='button' href='#' class='btn btn-default btn-xs' attr-uid='" . $this->getUID() . "'>";
        $image .= "<span class='glyphicon glyphicon-trash'></span>&nbsp;" . Ccsd_Form::getDefaultTranslator()->translate('Supprimer');
        $image .= "</a>";
        $image .= "</div>";

        switch ($placement) {
            case self::PREPEND:
                return $image . $content;
            case self::APPEND:
            default:
                return $content . $image;
        }
    }

    /**
     * @return mixed
     */
    public function getUuid()
    {
        $uuid = $this->getOption('uuid');

        if (isset($uuid)) {
            $this->setUuid($uuid);
        }

        return $this->_uid ?? Ccsd_Auth::getUid();
    }

    /**
     * @param string $uuid
     * @return Ccsd_Form_Decorator_Picture
     */
    public function setUuid(string $uuid = ''): self
    {
        $this->_uuid = $uuid;
        return $this;
    }
}