<?php

/**
 * Création d'un lien pour la navigation
 * @author yannick
 *
 */
class Ccsd_View_Helper_Pagelink
{
    public const PREFIX = '/';
    /**
     * Créé le lien d'une page
     * @param Zend_Navigation_Page $page
     * @param string $prefixUrl
     * @return string
     */
    public function pagelink(Zend_Navigation_Page $page, string $prefixUrl = self::PREFIX): string
    {
        $controller = $page->getController();
        $action = $page->getAction();

        if ($controller === '') {
            $href = \Episciences\Website\NavigationUrl::safeNavigationHref($action);
            // External links (scheme) and fragments are kept as is; site paths get the journal prefix
            if ($href === '' || $href[0] === '#' || preg_match('/^[a-z][a-z0-9+.\-]*:/i', $href) === 1) {
                return $href;
            }
            return $prefixUrl . ltrim($href, '/');
        }

        if ($controller === 'index' && $action === 'index') {
            return $prefixUrl;
        }

        return $prefixUrl . $controller . '/' . $action;

    }

}