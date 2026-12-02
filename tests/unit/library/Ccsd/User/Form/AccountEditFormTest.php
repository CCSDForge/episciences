<?php

declare(strict_types=1);

namespace unit\library\Ccsd\User\Form;

use Ccsd_User_Form_Accountedit;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_User_Form_Edit;
use PHPUnit\Framework\TestCase;
use Zend_Form;
use Zend_View;

/**
 * Accessibility and HTML5 autofill attributes on the account edit form.
 */
final class AccountEditFormTest extends TestCase
{
    private function xpath(Zend_Form $form): DOMXPath
    {
        $picture = $form->getElement('PHOTO')?->getDecorator('Picture');
        if ($picture !== false && $picture !== null && method_exists($picture, 'setUID')) {
            $picture->setUID(1);
        }
        $form->setView(new Zend_View());
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $form->render());
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function single(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    public function testAccountEditFormExposesAutocompleteRequiredAndHelpLinks(): void
    {
        $form = new Ccsd_User_Form_Accountedit();
        $xpath = $this->xpath($form);

        $civ = $this->single($xpath, '//input[@name="CIV"]');
        self::assertSame('honorific-prefix', $civ->getAttribute('autocomplete'));
        self::assertSame('CIV-help', $civ->getAttribute('aria-describedby'));

        $firstname = $this->single($xpath, '//input[@name="FIRSTNAME"]');
        self::assertSame('given-name', $firstname->getAttribute('autocomplete'));
        self::assertSame('required', $firstname->getAttribute('required'));

        $middlename = $this->single($xpath, '//input[@name="MIDDLENAME"]');
        self::assertSame('additional-name', $middlename->getAttribute('autocomplete'));

        $lastname = $this->single($xpath, '//input[@name="LASTNAME"]');
        self::assertSame('family-name', $lastname->getAttribute('autocomplete'));
        self::assertSame('required', $lastname->getAttribute('required'));
    }

    public function testAccountEditFormFlagsInvalidFieldsWithAriaInvalid(): void
    {
        $form = new Ccsd_User_Form_Accountedit();
        self::assertFalse($form->isValid(['FIRSTNAME' => '', 'LASTNAME' => '']));

        $xpath = $this->xpath($form);
        $firstname = $this->single($xpath, '//input[@name="FIRSTNAME"]');
        self::assertSame('true', $firstname->getAttribute('aria-invalid'));
        self::assertStringContainsString('FIRSTNAME-errors', $firstname->getAttribute('aria-describedby'));
    }

    public function testEpisciencesEditFormConfiguresSubFormLegendsAndAccessibility(): void
    {
        $form = new Episciences_User_Form_Edit();

        $ccsd = $form->getSubForm('ccsd');
        $episciences = $form->getSubForm('episciences');

        self::assertNotNull($ccsd);
        self::assertNotNull($episciences);
        self::assertSame('Informations du compte', $ccsd->getLegend());
        self::assertSame('Profil public (facultatif)', $episciences->getLegend());
        self::assertSame('nickname', $episciences->getElement('SCREEN_NAME')?->getAttrib('autocomplete'));
        self::assertSame('ORCID-help', $episciences->getElement('ORCID')?->getAttrib('aria-describedby'));
        self::assertSame('700', $episciences->getElement('BIOGRAPHY')?->getAttrib('maxlength'));
    }

    public function testInvalidWebsiteUrlsAreRejectedWithAnErrorInsteadOfSilentlyDropped(): void
    {
        $form = new Episciences_User_Form_Edit();
        $webSites = $form->getSubForm('episciences')?->getElement('WEB_SITES');
        self::assertNotNull($webSites);

        self::assertFalse($webSites->isValid(['not-a-url']));
        self::assertNotEmpty($webSites->getMessages());

        self::assertFalse($webSites->isValid(['javascript:alert(1)']));
        self::assertFalse($webSites->isValid(['ftp://example.org/file']));

        self::assertTrue($webSites->isValid(['https://example.org', 'http://sub.example.org/path']));
        self::assertTrue($webSites->isValid([]));
        self::assertFalse($webSites->isValid(['https://example.org/' . str_repeat('a', 2048)]));
    }

    public function testAffiliationsEnforceMaxLengthAndWrapperEscapesHtml(): void
    {
        $form = new Episciences_User_Form_Edit();
        $affiliations = $form->getSubForm('episciences')?->getElement('AFFILIATIONS');
        self::assertNotNull($affiliations);

        self::assertTrue($affiliations->isValid(['  CNRS & CCSD  ']));
        self::assertFalse($affiliations->isValid([str_repeat('a', 256)]));

        $affiliations->setView(new Zend_View());
        $affiliations->setValue(['CNRS & "CCSD"', 'CNRS &gt; CCSD']);
        $rendered = $affiliations->render();

        self::assertStringContainsString('>CNRS &amp; &quot;CCSD&quot;', $rendered);
        self::assertStringContainsString('>CNRS &gt; CCSD', $rendered);
        self::assertStringNotContainsString('>CNRS &amp;gt; CCSD', $rendered);
        self::assertStringNotContainsString('CNRS &amp; &quot;CCSD&quot;...', $rendered);
        self::assertStringContainsString('aria-label=', $rendered);
    }

    public function testAccountEditFormHasNoOrphanDdAndLabelsPhotoPreviewInput(): void
    {
        $form = new Ccsd_User_Form_Accountedit();
        $xpath = $this->xpath($form);

        self::assertSame(0, $xpath->query('//dd[@id="csrf_token-element"]')?->length);

        $photoPreview = $this->single($xpath, '//input[@id="value_PHOTO"]');
        self::assertNotSame('', $photoPreview->getAttribute('aria-label'));
    }
}
