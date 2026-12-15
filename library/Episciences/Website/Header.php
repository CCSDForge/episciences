<?php

class Episciences_Website_Header extends Ccsd_Website_Header
{

    /**
     * @var mixed|string
     */
    protected string $_langDir;

    /**
     * @param string|null $reviewPath directory of the journal (REVIEW_PATH by default)
     */
    public function __construct(?string $reviewPath = null)
    {
        $reviewPath ??= REVIEW_PATH;
        $this->_fieldSID = 'RVID';
        $this->_sid = RVID;

        parent::__construct($this->_sid);

        $this->_publicDir = $reviewPath . 'public/';
        $this->_publicUrl = REVIEW_URL;
        $this->_langDir = $reviewPath . 'languages/';
        $this->_layoutDir = $reviewPath . 'layout/';
        try {
            $this->_languages = Zend_Registry::get('languages');
        } catch (Zend_Exception $e) {
            trigger_error($e->getMessage());
        }
    }
}
