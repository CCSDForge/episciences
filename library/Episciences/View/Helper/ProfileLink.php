<?php

declare(strict_types=1);

namespace Episciences\View\Helper;

use Ccsd_User_Models_User;
use Episciences\User\ProfileAccess;
use Episciences\User\ProfileAccessPolicy;
use Episciences\User\UserPhotoHelper;
use Episciences_Auth;
use Zend_View_Helper_Abstract;

/**
 * Links to user profiles, addressed by UUID and shown only when the visitor may see the profile.
 *
 * The URLs go through the router (url() view helper, reset), so that they carry the journal prefix
 * on the branches serving each journal under its own path. A link opens the profile card in a dialog
 * (public/js/user/profile-dialog.js) and falls back to the profile page without JavaScript.
 *
 * Usage in a view: $this->profileLink()->button($uid, $uuid, $screenName).
 */
final class ProfileLink extends Zend_View_Helper_Abstract
{
    private const string ICON_CLASS = 'fa-regular fa-address-card';
    private const string DEFAULT_PHOTO = '/img/user.svg';

    public function profileLink(): self
    {
        return $this;
    }

    /**
     * URL of the profile page, null when the visitor may not see the profile.
     */
    public function url(int $uid, mixed $uuid): ?string
    {
        if (!$this->isViewable($uid, $uuid)) {
            return null;
        }

        return $this->route('view', ['uuid' => strtolower((string)$uuid)]);
    }

    /**
     * URL of the profile card loaded in the dialog, null when the visitor may not see the profile.
     */
    public function cardUrl(int $uid, mixed $uuid): ?string
    {
        if (!$this->isViewable($uid, $uuid)) {
            return null;
        }

        return $this->route('card', ['uuid' => strtolower((string)$uuid)]);
    }

    /**
     * URL of the photo of the account; user/photo answers the default image to whoever may not see it.
     */
    public function photoUrl(mixed $uuid, string $size): string
    {
        if (!ProfileAccessPolicy::isWellFormedUuid($uuid)) {
            // Without UUID, user/photo would answer the photo of the logged-in user
            return self::DEFAULT_PHOTO;
        }

        return $this->route('photo', ['uuid' => strtolower((string)$uuid), 'size' => $size]);
    }

    /**
     * URL of the large photo of the account, of its initials avatar when it has no photo.
     * One's own photo carries its version: it changes with each upload, the version keeps the browser cache fresh.
     */
    public function avatarUrl(int $uid, mixed $uuid, string $screenName): string
    {
        return UserPhotoHelper::photoOrInitialsUrl(
            $uid,
            $screenName,
            function () use ($uid, $uuid): string {
                $url = $this->photoUrl($uuid, Ccsd_User_Models_User::IMG_NAME_LARGE);
                if ($uid === (int)Episciences_Auth::getUid()) {
                    $url .= '?v=' . Episciences_Auth::getPhotoVersion();
                }
                return $url;
            }
        );
    }

    /**
     * Data attributes opening the profile card from a context menu built in JavaScript
     * (data-profile-url, data-profile-card), empty when the visitor may not see the profile.
     */
    public function dataAttributes(int $uid, mixed $uuid): string
    {
        $url = $this->url($uid, $uuid);
        if ($url === null) {
            return '';
        }

        return sprintf(
            'data-profile-url="%s" data-profile-card="%s"',
            $this->view->escape($url),
            $this->view->escape((string)$this->cardUrl($uid, $uuid))
        );
    }

    /**
     * Icon button opening the profile, empty when the visitor may not see the profile.
     */
    public function button(int $uid, mixed $uuid, string $screenName, string $class = 'btn btn-default'): string
    {
        $label = sprintf($this->view->translate('Voir le profil de %s'), $screenName);
        $icon = sprintf('<span class="%s" aria-hidden="true" style="margin: 0.2rem"></span>', self::ICON_CLASS);

        return $this->anchor($uid, $uuid, $icon, ['class' => $class, 'aria-label' => $label, 'title' => $label]);
    }

    /**
     * The name, as a link to the profile when the visitor may see it, as escaped text otherwise.
     */
    public function name(int $uid, mixed $uuid, string $screenName): string
    {
        $text = $this->view->escape($screenName);

        return $this->anchor($uid, $uuid, $text) ?: $text;
    }

    /**
     * @param string $content HTML content of the link, already escaped
     * @param array<string, string> $attributes
     */
    private function anchor(int $uid, mixed $uuid, string $content, array $attributes = []): string
    {
        $url = $this->url($uid, $uuid);
        if ($url === null) {
            return '';
        }

        $attributes = [
            'href' => $url,
            'data-profile-dialog' => '',
            'data-profile-card' => (string)$this->cardUrl($uid, $uuid),
            'aria-haspopup' => 'dialog',
        ] + $attributes;

        $html = '';
        foreach ($attributes as $name => $value) {
            $html .= sprintf(' %s="%s"', $name, $this->view->escape($value));
        }

        return '<a' . $html . '>' . $content . '</a>';
    }

    private function isViewable(int $uid, mixed $uuid): bool
    {
        return $uid > 0
            && ProfileAccessPolicy::isWellFormedUuid($uuid)
            && ProfileAccess::current()->canView($uid);
    }

    /**
     * @param array<string, string> $params
     */
    private function route(string $action, array $params): string
    {
        return $this->view->url(['controller' => 'user', 'action' => $action] + $params, null, true);
    }
}
