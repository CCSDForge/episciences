<?php

declare(strict_types=1);

namespace Episciences\User\Validate;

use Closure;
use Episciences\User\PasswordPolicy;
use Zend_Registry;
use Zend_Translate;
use Zend_Translate_Adapter;
use Zend_Validate_Interface;

/**
 * New password of an account (see PasswordPolicy): long enough, not too long, and neither the login nor the e-mail
 * address of the account. The identifiers are the ones given to the constructor (known account) and, on account
 * creation, the USERNAME and EMAIL fields of the submitted form.
 */
final class NewPassword implements Zend_Validate_Interface
{
    public const TOO_SHORT = 'passwordTooShort';
    public const TOO_LONG = 'passwordTooLong';
    public const IS_AN_IDENTIFIER = 'passwordIsAnIdentifier';

    private const MESSAGES = [
        self::TOO_SHORT => 'Le mot de passe doit contenir au moins %d caractères.',
        self::TOO_LONG => 'Le mot de passe ne doit pas dépasser %d caractères.',
        self::IS_AN_IDENTIFIER => "Le mot de passe ne doit pas être votre nom d'utilisateur ni votre adresse e-mail.",
    ];

    /** Form fields holding identifiers of the account being created */
    private const CONTEXT_IDENTIFIERS = ['USERNAME', 'EMAIL'];

    /** @var array<string, string> */
    private array $messages = [];

    /** @var Closure(string): string */
    private Closure $translate;

    /**
     * @param list<?string> $identifiers login and e-mail address of the account, when known
     * @param ?Closure(string): string $translate defaults to the application translator, when there is one
     */
    public function __construct(private readonly array $identifiers = [], ?Closure $translate = null)
    {
        $this->translate = $translate ?? self::applicationTranslator();
    }

    /**
     * @param mixed $value
     * @param mixed $context the submitted form
     */
    public function isValid($value, $context = null): bool
    {
        $this->messages = [];
        $password = is_string($value) ? $value : '';
        $length = PasswordPolicy::length($password);

        if ($length < PasswordPolicy::MIN_LENGTH) {
            $this->fail(self::TOO_SHORT, PasswordPolicy::MIN_LENGTH);
        } elseif ($length > PasswordPolicy::MAX_LENGTH) {
            $this->fail(self::TOO_LONG, PasswordPolicy::MAX_LENGTH);
        }

        if (PasswordPolicy::isAnIdentifier($password, [...$this->identifiers, ...self::contextIdentifiers($context)])) {
            $this->fail(self::IS_AN_IDENTIFIER);
        }

        return $this->messages === [];
    }

    /**
     * @return array<string, string>
     */
    public function getMessages(): array
    {
        return $this->messages;
    }

    private function fail(string $key, int $count = 0): void
    {
        $this->messages[$key] = sprintf(($this->translate)(self::MESSAGES[$key]), $count);
    }

    /**
     * @return list<?string>
     */
    private static function contextIdentifiers(mixed $context): array
    {
        if (!is_array($context)) {
            return [];
        }

        $identifiers = [];
        foreach (self::CONTEXT_IDENTIFIERS as $field) {
            $identifiers[] = isset($context[$field]) && is_string($context[$field]) ? $context[$field] : null;
        }

        return $identifiers;
    }

    /**
     * @return Closure(string): string
     */
    private static function applicationTranslator(): Closure
    {
        return static function (string $message): string {
            if (!Zend_Registry::isRegistered('Zend_Translate')) {
                return $message;
            }

            $translator = Zend_Registry::get('Zend_Translate');
            if ($translator instanceof Zend_Translate) {
                $translator = $translator->getAdapter();
            }

            return $translator instanceof Zend_Translate_Adapter ? (string)$translator->translate($message) : $message;
        };
    }
}
