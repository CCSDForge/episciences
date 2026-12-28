<?php

declare(strict_types=1);

namespace Episciences\View\Helper;

use Episciences\User\SocialMediaProfile;
use Zend_View;
use Zend_View_Helper_Abstract;

/**
 * Icon link to the social media profile of an account.
 *
 * Usage in a view: $this->socialMediaLink()->button($handle, $screenName).
 */
final class SocialMediaLink extends Zend_View_Helper_Abstract
{
    /** @var Zend_View */
    public $view;

    public function socialMediaLink(): self
    {
        return $this;
    }

    /**
     * Icon button opening the profile in a new window, empty when the handle does not designate a profile.
     */
    public function button(?string $handle, string $screenName): string
    {
        $profile = SocialMediaProfile::fromHandle($handle);
        if ($profile === null) {
            return '';
        }

        $label = $this->view->escape(sprintf(
            '%s (%s)',
            sprintf($this->view->translate('Voir le profil %1$s de %2$s'), $profile->network->value, $screenName),
            $this->view->translate('nouvelle fenêtre')
        ));

        return sprintf(
            '<a class="btn btn-default" href="%s" target="_blank" rel="noopener noreferrer" aria-label="%s" title="%s">'
            . '<span class="%s" aria-hidden="true" style="margin: 0.2rem"></span></a>',
            $this->view->escape($profile->url()),
            $label,
            $label,
            $profile->network->iconClass()
        );
    }
}
