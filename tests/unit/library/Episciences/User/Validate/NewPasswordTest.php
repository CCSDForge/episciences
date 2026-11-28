<?php

declare(strict_types=1);

namespace unit\library\Episciences\User\Validate;

use Episciences\User\PasswordPolicy;
use Episciences\User\Validate\NewPassword;
use PHPUnit\Framework\TestCase;

/**
 * New password of an account: long enough, not too long, and neither the login nor the e-mail address
 */
final class NewPasswordTest extends TestCase
{
    /**
     * @param list<?string> $identifiers
     */
    private function validator(array $identifiers = []): NewPassword
    {
        return new NewPassword($identifiers, static fn(string $message): string => $message);
    }

    public function testAPasswordOfTheMinimumLengthIsAccepted(): void
    {
        self::assertTrue($this->validator()->isValid(str_repeat('a', PasswordPolicy::MIN_LENGTH)));
    }

    public function testAShorterPasswordIsRefusedWithTheMinimumLength(): void
    {
        $validator = $this->validator();

        self::assertFalse($validator->isValid(str_repeat('a', PasswordPolicy::MIN_LENGTH - 1)));
        self::assertSame(
            [NewPassword::TOO_SHORT => 'Le mot de passe doit contenir au moins 12 caractères.'],
            $validator->getMessages()
        );
    }

    public function testTheLengthCountsCharactersNotBytes(): void
    {
        // 11 characters, 22 bytes
        self::assertFalse($this->validator()->isValid(str_repeat('é', PasswordPolicy::MIN_LENGTH - 1)));
        self::assertTrue($this->validator()->isValid(str_repeat('é', PasswordPolicy::MIN_LENGTH)));
    }

    public function testATooLongPasswordIsRefused(): void
    {
        $validator = $this->validator();

        self::assertTrue($validator->isValid(str_repeat('a', PasswordPolicy::MAX_LENGTH)));
        self::assertFalse($validator->isValid(str_repeat('a', PasswordPolicy::MAX_LENGTH + 1)));
        self::assertArrayHasKey(NewPassword::TOO_LONG, $validator->getMessages());
    }

    public function testTheIdentifiersOfTheAccountAreRefusedWhateverTheirCase(): void
    {
        $validator = $this->validator(['jean.dupont-1', 'Jean.Dupont@example.org']);

        self::assertFalse($validator->isValid('JEAN.DUPONT-1'));
        self::assertSame([NewPassword::IS_AN_IDENTIFIER], array_keys($validator->getMessages()));
        self::assertFalse($validator->isValid(' jean.dupont@example.org '));
        self::assertTrue($validator->isValid('jean.dupont-1 is my account'));
    }

    public function testOnAccountCreationTheSubmittedLoginAndAddressAreRefused(): void
    {
        $validator = $this->validator();
        $context = ['USERNAME' => 'a-new-account', 'EMAIL' => 'someone@example.org'];

        self::assertFalse($validator->isValid('a-new-account', $context));
        self::assertFalse($validator->isValid('someone@example.org', $context));
        self::assertTrue($validator->isValid('another long password', $context));
    }

    public function testAnEmptyIdentifierRefusesNothing(): void
    {
        self::assertTrue($this->validator(['', null])->isValid('a long enough password'));
    }

    public function testAnyValueThatIsNotTextIsRefused(): void
    {
        self::assertFalse($this->validator()->isValid(['a long enough password']));
    }

    public function testTheMessagesAreTranslated(): void
    {
        $validator = new NewPassword([], static fn(string $message): string => 'EN: ' . $message);

        $validator->isValid('short');

        self::assertSame('EN: Le mot de passe doit contenir au moins 12 caractères.', $validator->getMessages()[NewPassword::TOO_SHORT]);
    }
}
