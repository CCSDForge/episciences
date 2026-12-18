<?php

use Episciences\View\Helper\FormDate;

/**
 * Date field rendered as a native <input type="date"> (Episciences\View\Helper\FormDate): the
 * browser provides the calendar, its keyboard access and its localisation. The value is in
 * ISO format (YYYY-MM-DD); the bounds attr-mindate / attr-maxdate become min / max.
 * The _start / _end ranges are kept consistent by public/js/datepicker/datepicker.js.
 */
class Ccsd_Form_Decorator_Date extends Zend_Form_Decorator_HtmlTag
{
    public function render($content)
    {
        /* @var Zend_Form_Element_Text $element */
        $element = $this->getElement();
        $view    = $element->getView();
        if (null === $view) {
            return $content;
        }

        if ($element->getAttrib('id') == '') {
            $element->setAttrib('id', $element->getName() . '-id');
        }

        $class = 'form-control input-sm datepicker';
        if (strpos((string) $element->getAttrib('class'), 'meta-complete') !== false) {
            $class .= ' meta-complete';
        }
        $element->setAttrib('class', $class);

        // Instantiated here: the view of a form built outside the application bootstrap does not
        // know the Episciences\View\Helper path
        $helper = new FormDate();
        $helper->setView($view);

        return $helper->formDate($element->getName(), $element->getValue(), $element->getAttribs());
    }
}
