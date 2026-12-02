<?php

declare(strict_types=1);

namespace unit\library\Ccsd\User\Form;

use Ccsd_User_Form_AccountEditEmail;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences\User\Validate\EmailAvailability;
use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Accessibility of the new e-mail address field: help and errors are linked to the field,
 * an invalid value is flagged, and the decorative icon is hidden from assistive technologies.
 */
final class AccountEditEmailTest extends TestCase
{
    /**
     * @param ?array<string, string> $posted values submitted before rendering, if any
     */
    private function renderField(?array $posted, string $currentEmail = ''): DOMXPath
    {
        $form = new Ccsd_User_Form_AccountEditEmail(['excludeUid' => 1, 'currentEmail' => $currentEmail]);
        $email = $form->getElement('EMAIL');
        if ($email !== null) {
            // Avoid database lookups during unit tests while keeping EmailAddress and StringLength validators
            $email->removeValidator(EmailAvailability::class);
            $email->addValidator(new EmailAvailability(1, 'Address already taken.', static fn(): array => []));
        }
        $form->setView(new Zend_View());
        if ($posted !== null) {
            $form->isValid($posted);
        }
        $html = (string)$form->getElement('EMAIL')?->render();

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function input(DOMXPath $xpath): DOMElement
    {
        $input = $xpath->query('//input[@name="EMAIL"]')->item(0);
        self::assertInstanceOf(DOMElement::class, $input);
        return $input;
    }

    public function testTheFieldRefersToItsHelpAndHelpsTheInput(): void
    {
        $xpath = $this->renderField(null);
        $input = $this->input($xpath);

        self::assertSame('EMAIL-help', $input->getAttribute('aria-describedby'));
        self::assertSame(1, $xpath->query('//*[@id="EMAIL-help"]')->length);
        self::assertSame('email', $input->getAttribute('autocomplete'));
        self::assertSame('email', $input->getAttribute('inputmode'));
        self::assertFalse($input->hasAttribute('aria-invalid'));
        self::assertSame(1, $xpath->query('//span[@class="input-group-addon"][@aria-hidden="true"]')->length);
    }

    public function testAnInvalidAddressIsFlaggedAndItsErrorFollowsTheField(): void
    {
        $xpath = $this->renderField(['EMAIL' => 'not an address']);
        $input = $this->input($xpath);

        self::assertSame('true', $input->getAttribute('aria-invalid'));
        self::assertSame('EMAIL-help EMAIL-errors', $input->getAttribute('aria-describedby'));
        $errors = $xpath->query('//*[@id="EMAIL-errors"]')->item(0);
        self::assertInstanceOf(DOMElement::class, $errors);
        self::assertNotSame('', trim($errors->textContent));
        // the error comes after the input group in the reading order
        self::assertSame(1, $xpath->query('//div[@class="input-group"]/following-sibling::*[@id="EMAIL-errors"]')->length);
    }

    public function testTheCurrentAddressIsRejected(): void
    {
        $xpath = $this->renderField(['EMAIL' => 'Current@Example.org'], 'current@example.org');

        self::assertSame('true', $this->input($xpath)->getAttribute('aria-invalid'));
        $errors = $xpath->query('//*[@id="EMAIL-errors"]')->item(0);
        self::assertInstanceOf(DOMElement::class, $errors);
        self::assertStringContainsString("différente de l'adresse actuelle", $errors->textContent);
    }

    public function testADifferentAddressIsAccepted(): void
    {
        $xpath = $this->renderField(['EMAIL' => 'new@example.org'], 'current@example.org');

        self::assertFalse($this->input($xpath)->hasAttribute('aria-invalid'));
    }
}
