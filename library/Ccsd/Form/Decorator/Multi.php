<?php

class Ccsd_Form_Decorator_Multi extends Zend_Form_Decorator_HtmlTag
{

    public $values = array();

    // JS function names, set by Ccsd_Form_Decorator_Group
    public $add;
    public $modify;
    public $delete;

    public function render($content)
    {
        $element = $this->getElement();
        if (!$element instanceof Ccsd_Form_Element_MultiText) {
            return $content;
        }

        $view = $element->getView();
        if (!$view instanceof Zend_View_Interface) {
            return $content;
        }

        $isArray = $element->isArray();
        $element->setIsArray(false);
        
        $mode = $this->getOption('mode');
        if (!$mode) {
            $mode = 'default';
        }

        $xhtml = "";
        
        $class = $this->getOption('class');
        $style = $this->getOption('style');

        $xhtml .= $this->{"render_" . $mode}($element, $class, $style);
        
        $element->setIsArray($isArray);

        return $content . $xhtml;
    }

    /** @param Ccsd_Form_Element_MultiText $element */
    protected function render_default ($element, $class, $style) 
    {
        $translator = Ccsd_Form::getDefaultTranslator();
        $label = $element->isClone()
            ? (string)$translator->translate('Ajouter')
            : (string)$translator->translate('Supprimer');
        $escapedLabel = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $xhtml = "<button type='button' class='$class' style='$style' aria-label='$escapedLabel' ";
        
        if ($element->isClone()) {
            $xhtml .= "onclick='" . $this->add . "(this, \"" . $element->getFullyQualifiedName() . "\");'";
        } else {
            $xhtml .= "onclick='" . $this->delete . "(this, \"" . $element->getFullyQualifiedName() . "\");'";
        }
        
        if ($element->isClone()) {
            $xhtml .= " data-toggle='tooltip' data-placement='right' data-original-title='$escapedLabel'><i class='glyphicon glyphicon-plus' aria-hidden='true'></i>";
        } else {
            $xhtml .= " data-toggle='tooltip' data-placement='right' data-original-title='$escapedLabel'><i class='glyphicon glyphicon-trash' aria-hidden='true'></i>";
        }
        
        $xhtml .= "</button>";
        
        return $xhtml;
    }
    
    protected function render_edit ($element, $class, $style)
    {
        $label = (string)Ccsd_Form::getDefaultTranslator()->translate('Modifier');
        $escapedLabel = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $xhtml = "<button type='button' class='$class' style='$style' aria-label='$escapedLabel' title='$escapedLabel' ";
        $xhtml .= "onclick='" . $this->modify . "(this, \"" . $element->getFullyQualifiedName() . "\");'";
        $xhtml .= ">";
        $xhtml .= "<i class='glyphicon glyphicon-pencil' aria-hidden='true'></i>";
        $xhtml .= "</button>";
        return $xhtml;
    }
}