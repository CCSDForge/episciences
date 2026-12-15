<?php

class Episciences_Website_Header extends Ccsd_Website_Header
{

	/**
	 * @param string|null $reviewPath directory of the journal (REVIEW_PATH by default)
	 */
	public function __construct(?string $reviewPath = null)
	{
		$reviewPath ??= REVIEW_PATH;
		$this->_fieldSID = 'RVID';
		$this->_sid = RVID;
		$this->_publicDir = $reviewPath . 'public/';
		$this->_publicUrl = REVIEW_URL;
		$this->_langDir = $reviewPath . 'languages/';
		$this->_layoutDir = $reviewPath . 'layout/';
		$this->_languages = Zend_Registry::get('languages');
	}
}
