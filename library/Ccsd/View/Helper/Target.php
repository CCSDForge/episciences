<?php
class Ccsd_View_Helper_Target extends Zend_View_Helper_Abstract
{
    const BLANK_TARGET   = '_blank';
    const SELF_TARGET    = '_self';
    const PARENT_TARGET  = '_parent';
    const TOP_TARGET     = '_top';

    public function target($target) {
        $safe = \Episciences\Website\NavigationUrl::sanitizeHelperTarget($target);
        if ($safe === '') {
            return "";
        }
        return "onclick=\"this.target='{$safe}'\"";
    }
}