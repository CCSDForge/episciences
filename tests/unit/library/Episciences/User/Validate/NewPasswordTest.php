<?php

declare(strict_types=1);

namespace unit\library\Episciences\User\Validate;

use Episciences\User\PasswordPolicy;
use Episciences\User\Validate\NewPassword;
use PHPUnit\Framework\TestCase;

/**
 * New password of an account: long enough, not too long, without the account identifiers, hard to guess
 */
final class NewPasswordTest extends TestCase
{
    private const STRONG = 'le chat mange 3 pommes';

    /**
     * @param list<?string> $identifiers
     */
    private function validator(array $identifiers = []): NewPassword
    {
        return new NewPassword($identifiers, static fn(string $message): string => $message);
    }

    public function testAPhraseOfSeveralWordsIsAccepted(): void
    {
        self::assertTrue($this->validator()->isValid(self::STRONG));
        self::assertTrue($this->validator()->isValid('Xk9#mQ2$vL7p'), '12 random characters');
    }

    public function testAShorterPasswordIsRefusedWithTheMinimumLength(): void
    {
        $validator = $this->validator();

        self::assertFalse($validator->isValid('Xk9#mQ2$vL7'));
        self::assertSame(
            [NewPassword::TOO_SHORT => 'Le mot de passe doit contenir au moins 12 caractères.'],
            $validator->getMessages()
        );
    }

    public function testTheLengthCountsCharactersNotBytes(): void
    {
        // 11 characters, 22 bytes
        self::assertArrayHasKey(NewPassword::TOO_SHORT, $this->messagesOf(str_repeat('é', PasswordPolicy::MIN_LENGTH - 1)));
        self::assertArrayNotHasKey(NewPassword::TOO_SHORT, $this->messagesOf(str_repeat('é', PasswordPolicy::MIN_LENGTH)));
    }

    public function testATooLongPasswordIsRefused(): void
    {
        self::assertArrayHasKey(NewPassword::TOO_LONG, $this->messagesOf(str_repeat('a', PasswordPolicy::MAX_LENGTH + 1)));
    }

    /**
     * @return array<string, string>
     */
    private function messagesOf(string $password): array
    {
        $validator = $this->validator();
        $validator->isValid($password);

        return $validator->getMessages();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function guessablePasswords(): iterable
    {
        yield 'common word, year and punctuation' => ['Password2024!!'];
        yield 'keyboard row' => ['qwertyuiopasdf'];
        yield 'repetition' => ['aaaaaaaaaaaaaaaa'];
        yield 'common password and digits' => ['password123456'];
    }

    /**
     * @dataProvider guessablePasswords
     */
    public function testAGuessablePasswordIsRefused(string $password): void
    {
        self::assertSame([NewPassword::TOO_GUESSABLE], array_keys($this->messagesOf($password)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function passwordsWithPersonalWords(): iterable
    {
        yield 'login' => ['JDUPONT the great 2026'];
        yield 'e-mail local part without its separators' => ['JeanDupont is here 75'];
        yield 'long part of the e-mail address' => ['Mr-Dupont-du-75-xyz'];
        yield 'site name' => ['my Episciences password'];
    }

    /**
     * @dataProvider passwordsWithPersonalWords
     */
    public function testAPasswordWithAPersonalWordIsRefused(string $password): void
    {
        $validator = $this->validator(['jdupont', 'jean.dupont@example.org']);

        self::assertFalse($validator->isValid($password));
        self::assertSame([NewPassword::CONTAINS_PERSONAL_WORD], array_keys($validator->getMessages()));
    }

    public function testAShortPartOfTheAddressIsAllowed(): void
    {
        // "jean" is a common first name: only the parts of 5 characters or more are refused
        self::assertTrue($this->validator(['jean.dupont@example.org'])->isValid('jean likes 3 green apples'));
    }

    public function testOnAccountCreationTheSubmittedLoginAndAddressAreRefused(): void
    {
        $validator = $this->validator();
        $context = ['USERNAME' => 'zorglub', 'EMAIL' => 'someone@example.org'];

        self::assertFalse($validator->isValid('zorglub and 3 green apples', $context));
        self::assertTrue($validator->isValid(self::STRONG, $context));
    }

    public function testAnEmptyIdentifierRefusesNothing(): void
    {
        self::assertTrue($this->validator(['', null])->isValid(self::STRONG));
    }

    public function testAnyValueThatIsNotTextIsRefused(): void
    {
        self::assertFalse($this->validator()->isValid([self::STRONG]));
    }

    public function testTheMessagesAreTranslated(): void
    {
        $validator = new NewPassword([], static fn(string $message): string => 'EN: ' . $message);

        $validator->isValid('short');

        self::assertSame('EN: Le mot de passe doit contenir au moins 12 caractères.', $validator->getMessages()[NewPassword::TOO_SHORT]);
    }
}
