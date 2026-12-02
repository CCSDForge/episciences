<?php

class Ccsd_Form_Decorator_Wrapper extends Zend_Form_Decorator_HtmlTag
{

    public $indice;
    
    public function render($content)
    {
        $openOnly  = $this->getOption('openOnly');
                
        if ($openOnly) {
        
            $element = $this->getElement ();
 
            $value = strip_tags((string)$element->getValue());

            $length = (int)$element->getLength();
            if ($length > 0 && mb_strlen($value) > $length) {
                $value = mb_substr($value, 0, $length) . '...';
            }

            $view = $element->getView();
            $content .= $view instanceof Zend_View_Interface
                ? $view->escape($value)
                : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            
            if ($element instanceof Ccsd_Form_Element_MultiTextLang) {

                $aLangs = $element->getLanguages();
                
                $content .= " (";
                $content .= isset ($aLangs[$this->indice]) ? ucfirst($aLangs[$this->indice]) : $this->indice;                
                $content .= ")";
                 
            }
        }

        return parent::render( $content );
    }
}