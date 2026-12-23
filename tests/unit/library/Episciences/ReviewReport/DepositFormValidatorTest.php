<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use DateTimeImmutable;
use Episciences\ReviewReport\DepositForm;
use Episciences\ReviewReport\DepositFormValidator;
use Episciences\ReviewReport\Licence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DepositFormValidatorTest extends TestCase
{
    public function testValidAnswers(): void
    {
        $form = $this->validate();

        self::assertInstanceOf(DepositForm::class, $form);
        self::assertSame('Ada Lovelace', $form->authors[0]->fullName());
        self::assertSame(['math', 'spi.meca'], $form->domains);
        self::assertSame(Licence::BySa, $form->licence);
        self::assertSame('2026-03-04', $form->reportDate);
        self::assertSame([], $form->reviewers);
        self::assertSame([], $form->consents(42, new DateTimeImmutable()));
    }

    /**
     * @param array<string, mixed> $answers
     */
    #[DataProvider('invalidAnswers')]
    public function testAnErrorIsTiedToItsField(array $answers, string $field): void
    {
        $errors = $this->validate($answers);

        self::assertIsArray($errors);
        self::assertSame([$field], array_keys($errors));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidAnswers(): iterable
    {
        yield 'no author' => [['authors' => '[]'], 'authors'];
        yield 'authors not in JSON' => [['authors' => '{'], 'authors'];
        yield 'authors as an array' => [['authors' => ['x']], 'authors'];
        yield 'author without family name' => [['authors' => self::authors(['family' => ' '])], 'author-0-family'];
        yield 'reviewer without consent' => [['authors' => self::authors(['role' => 'reviewer'])], 'author-0-consent'];
        yield 'consent that is not true' => [['authors' => self::authors(['role' => 'reviewer', 'consent' => 'no'])], 'author-0-consent'];
        yield 'reviewer named with another role' => [['authors' => self::authors(['given' => 'GRACE', 'family' => 'hopper'])], 'author-0-consent'];
        yield 'reviewer with their names swapped' => [['authors' => self::authors(['given' => 'Hopper', 'family' => 'Grace'])], 'author-0-consent'];
        yield 'reviewer without the accents of their name' => [['authors' => self::authors(['given' => 'Emilie', 'family' => 'du Chatelet'])], 'author-0-consent'];
        yield 'no domain' => [['domains' => []], 'domains'];
        yield 'invalid domain' => [['domains' => ['<b>', ['math']]], 'domains'];
        yield 'invalid language' => [['language' => 'english'], 'language'];
        yield 'unknown licence' => [['licence' => 'https://example.org/'], 'licence'];
        yield 'future date' => [['report_date' => '2026-05-02'], 'report_date'];
        yield 'day out of the calendar' => [['report_date' => '2026-02-31'], 'report_date'];
        yield 'date as an array' => [['report_date' => ['2026-01-01']], 'report_date'];
        yield 'PDF not checked' => [['anonymity' => null], 'anonymity'];
    }

    public function testTheConsentOfAReviewerIsKeptWithWhoConfirmedItAndWhen(): void
    {
        $form = $this->validate(['authors' => self::authors(['given' => 'Grace', 'family' => 'Hopper', 'role' => 'reviewer', 'consent' => true])]);

        self::assertInstanceOf(DepositForm::class, $form);
        self::assertSame(
            [['name' => 'Grace Hopper', 'confirmedBy' => 42, 'date' => '2026-05-01T10:00:00+00:00']],
            $form->consents(42, new DateTimeImmutable('2026-05-01T10:00:00+00:00'))
        );
    }

    /**
     * @param array<string, mixed> $answers
     * @return DepositForm|array<string, string>
     */
    private function validate(array $answers = []): DepositForm|array
    {
        return (new DepositFormValidator(['Grace  Hopper', 'Émilie du Châtelet'], new DateTimeImmutable('2026-05-01')))->validate($answers + [
            'authors' => self::authors(),
            'domains' => ['math', 'spi.meca', 'math'],
            'language' => 'en',
            'licence' => Licence::BySa->value,
            'report_date' => '2026-03-04',
            'anonymity' => '1',
        ]);
    }

    /**
     * @param array<string, mixed> $author
     */
    private static function authors(array $author = []): string
    {
        return json_encode([$author + ['given' => 'Ada', 'family' => 'Lovelace', 'role' => 'author']], JSON_THROW_ON_ERROR);
    }
}
