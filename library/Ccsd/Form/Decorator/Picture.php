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
        if (null === $this->getElement()->getView()) {
            return $content;
        }

        $uid = (int)$this->getUID();
        $editedUser = $this->editedOtherUser($uid);

        $image = Ccsd_User_Models_User::hasPhoto($uid)
            ? $this->photoHtml($uid, $editedUser)
            : $this->initialsHtml($editedUser);

        if ($image === '') {
            return $content;
        }

        $image = '<div class="col-md-3 user-photo-picture">' . $image . '</div>';

        return $this->getPlacement() === self::PREPEND ? $image . $content : $content . $image;
    }

    /**
     * The account being edited when it is not the logged-in one (switch user session), null otherwise.
     */
    private function editedOtherUser(int $uid): ?Episciences_User
    {
        $originalIdentity = Episciences_Auth::getOriginalIdentity();
        if (!$originalIdentity || (int)$originalIdentity->getUid() === $uid) {
            return null;
        }

        $target = new Episciences_User();
        $target->find($uid);

        return $target;
    }

    /**
     * Uploaded photo with its delete button, empty when the photo cannot be addressed.
     */
    private function photoHtml(int $uid, ?Episciences_User $editedUser): string
    {
        $src = PREFIX_URL . 'user/photo';

        if ($editedUser !== null) {
            // Photo of the account being edited: addressed by its UUID, never by its sequential UID
            $uuid = $editedUser->getUuid();
            if (!\Episciences\User\ProfileAccessPolicy::isWellFormedUuid($uuid)) {
                // Without it, user/photo would answer the photo of the logged-in user
                return '';
            }
            $src .= '/uuid/' . rawurlencode(strtolower((string)$uuid));
        }

        $src .= '/size/large?v=' . Episciences_Auth::getPhotoVersion();

        return '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" class="user-photo-normal img-responsive" alt=""/>'
            . '<br>'
            . '<a id="delete-photo" role="button" href="#" class="btn btn-default btn-xs" attr-uid="' . $uid . '">'
            . '<span class="glyphicon glyphicon-trash" aria-hidden="true"></span>&nbsp;'
            . htmlspecialchars((string)Ccsd_Form::getDefaultTranslator()->translate('Supprimer'), ENT_QUOTES, 'UTF-8')
            . '</a>';
    }

    /**
     * Initials avatar of an account without photo (no delete button), empty without a screen name.
     */
    private function initialsHtml(?Episciences_User $editedUser): string
    {
        if ($editedUser !== null) {
            $screenName = (string)$editedUser->getScreenName();
        } elseif (Episciences_Auth::isLogged()) {
            $screenName = (string)Episciences_Auth::getScreenName();
        } else {
            $screenName = '';
        }

        if ($screenName === '') {
            return '';
        }

        $initialsUrl = \Episciences\User\UserPhotoHelper::initialsPhotoUrl($screenName, (string)Episciences_Auth::getPhotoVersion());

        return '<img src="' . htmlspecialchars($initialsUrl, ENT_QUOTES, 'UTF-8') . '" class="user-photo-normal img-responsive" alt=""/>';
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