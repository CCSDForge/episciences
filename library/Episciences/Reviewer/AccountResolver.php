<?php

declare(strict_types=1);

use Episciences\User\EmailAlreadyInUseException;
use Episciences\User\EmailPolicy;
use Episciences\User\InvalidPersonNameException;
use Episciences\User\Token\AccountTokenRepository;
use Episciences\User\Token\TokenPurpose;
use Episciences\User\Validate\PersonName;
use Episciences\User\Validate\SupportedCharacters;
use Episciences\User\Validate\Username;

/**
 * Resolves (looks up or creates) a real CAS reviewer account from an invitation
 * that was sent to a temporary account / bare email address.
 *
 * The pure helpers (login generation, password generation) carry no side effect
 * and are unit-testable without a database; the lookup/creation helpers are thin
 * wrappers around the CAS user mapper and the Episciences reviewer entity.
 */
class Episciences_Reviewer_AccountResolver
{
    /** Fallback login base when neither the name nor the email yields usable characters. */
    public const DEFAULT_LOGIN_BASE = 'reviewer';

    /** Longest login base: leaves room for a numeric suffix within {@see Username::MAX_LENGTH}. */
    private const MAX_LOGIN_BASE_LENGTH = 80;

    /** Hard cap on suffix increments while searching for a free login. */
    private const MAX_LOGIN_ATTEMPTS = 100000;

    /**
     * Builds the base login: first letter of the first name + last name, lowercased
     * and transliterated to ASCII, keeping only [a-z0-9].
     *
     * When the first name OR the last name is empty, the local part of the email
     * (before '@') is used instead. A base too short for a login ({@see Username}) is completed with
     * {@see self::DEFAULT_LOGIN_BASE}, a long one is cut.
     *
     * @param string $firstname
     * @param string $lastname
     * @param string $email
     * @return string Non-empty login base (defaults to {@see self::DEFAULT_LOGIN_BASE}).
     */
    public static function generateLoginBase(string $firstname, string $lastname, string $email): string
    {
        $normalizedFirst = self::normalize($firstname);
        $normalizedLast = self::normalize($lastname);

        if ($normalizedFirst !== '' && $normalizedLast !== '') {
            $base = substr($normalizedFirst, 0, 1) . $normalizedLast;
        } else {
            $localPart = strstr($email, '@', true);
            $base = self::normalize($localPart === false ? $email : $localPart);
        }

        if (strlen($base) < Username::MIN_LENGTH) {
            $base .= self::DEFAULT_LOGIN_BASE;
        }

        return substr($base, 0, self::MAX_LOGIN_BASE_LENGTH);
    }

    /**
     * Returns an available login derived from the base, appending an incrementing
     * numeric suffix until the provided existence checker reports it free.
     *
     * @param string $base
     * @param callable(string):bool $exists Returns true when the candidate already exists.
     * @return string
     */
    public static function resolveAvailableLogin(string $base, callable $exists): string
    {
        $base = $base !== '' ? $base : self::DEFAULT_LOGIN_BASE;

        if (!$exists($base)) {
            return $base;
        }

        for ($suffix = 1; $suffix <= self::MAX_LOGIN_ATTEMPTS; $suffix++) {
            $candidate = $base . $suffix;
            if (!$exists($candidate)) {
                return $candidate;
            }
        }

        // Extremely unlikely fallback: append a random component.
        return $base . random_int(self::MAX_LOGIN_ATTEMPTS, PHP_INT_MAX);
    }

    /**
     * Generates a cryptographically strong random password containing at least one
     * lowercase letter, one uppercase letter, one digit and one symbol.
     *
     * @param int $length Desired length (forced to a minimum of 16).
     * @return string
     * @throws Exception When no source of randomness is available.
     */
    public static function generateStrongPassword(int $length = 32): string
    {
        $length = max(16, $length);

        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnpqrstuvwxyz';
        $digits = '23456789';
        $symbols = '!@#$%^&*()-_=+[]{}?';
        $all = $upper . $lower . $digits . $symbols;

        $chars = [
            self::randomChar($upper),
            self::randomChar($lower),
            self::randomChar($digits),
            self::randomChar($symbols),
        ];

        for ($i = count($chars); $i < $length; $i++) {
            $chars[] = self::randomChar($all);
        }

        // Fisher-Yates shuffle with a CSPRNG so the guaranteed characters are not
        // always at the front.
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /**
     * Returns the UID and username of the most recently modified VALID CAS account
     * for this email, or null when none exists.
     *
     * @param string $email
     * @return array{uid: int, username: string}|null
     * @throws Exception
     */
    public static function findValidAccountByEmail(string $email): ?array
    {
        $mapper = new Ccsd_User_Models_UserMapper();
        $account = $mapper->findMostRecentValidByEmail($email);

        if ($account === null) {
            return null;
        }

        return ['uid' => $account['UID'], 'username' => $account['USERNAME']];
    }

    /**
     * Returns the UID of the most recently modified VALID CAS account for this email,
     * or null when none exists.
     *
     * @param string $email
     * @return int|null
     * @throws Exception
     */
    public static function findValidAccountUidByEmail(string $email): ?int
    {
        $account = self::findValidAccountByEmail($email);

        return $account !== null ? $account['uid'] : null;
    }

    /**
     * Whether a CAS username already exists (valid or not).
     *
     * @param string $username
     * @return bool
     * @throws Exception
     */
    public static function usernameExists(string $username): bool
    {
        return (new Ccsd_User_Models_UserMapper())->usernameExists($username);
    }

    /**
     * Loads an existing CAS account as a reviewer, granting the reviewer role and
     * filling the screen name / language when missing. Does NOT change the session
     * identity.
     *
     * @param int $uid
     * @return Episciences_Reviewer|null Null when the CAS account cannot be loaded.
     * @throws RuntimeException When the screen name / language backfill fails to save.
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public static function attachExistingAccount(int $uid): ?Episciences_Reviewer
    {
        $user = new Episciences_Reviewer();
        $user->findWithCAS($uid);

        // findWithCAS() loads CAS + local data; an unknown UID leaves it unpopulated.
        if (!$user->getUid()) {
            return null;
        }

        $needsSave = false;

        if (!$user->getScreenName()) {
            $user->setScreenName($user->getFullName());
            $needsSave = true;
        }

        if (!$user->getLangueid()) {
            $user->setLangueid(Episciences_Review::DEFAULT_LANG);
            $needsSave = true;
        }

        if ($needsSave && $user->save() === false) {
            throw new RuntimeException(sprintf('Failed to save CAS account #%d while attaching reviewer role', $uid));
        }

        $user->addRole(Episciences_Acl::ROLE_REVIEWER);

        return $user;
    }

    /**
     * Creates a brand-new valid CAS reviewer account with a strong random password,
     * granting the reviewer role. Does NOT change the session identity.
     *
     * @param string $firstname
     * @param string $lastname
     * @param string $email
     * @param string|null $lang Two-letter language code; defaults to the review default.
     * @param string $login Pre-resolved, available login.
     * @param string $plainPassword Strong random password (will be hashed by the entity).
     * @param (callable(string): int[])|null $uidsFinder Injectable for tests; defaults to EmailPolicy's own lookup.
     * @return Episciences_Reviewer
     * @throws EmailAlreadyInUseException When the email is already used by another account
     *         (including a non-validated one: {@see findValidAccountByEmail()} only filters VALID=1,
     *         which is not enough to prevent a duplicate here).
     * @throws InvalidPersonNameException When a name is not plain text, or has characters that the account
     *         tables cannot store: the temporary accounts accept more characters, and those created before the
     *         validation of the names may hold any value.
     * @throws RuntimeException When the new account fails to save.
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public static function createReviewerAccount(
        string  $firstname,
        string  $lastname,
        string  $email,
        ?string $lang,
        string  $login,
        string  $plainPassword,
        ?callable $uidsFinder = null
    ): Episciences_Reviewer
    {
        $normalizedEmail = EmailPolicy::normalize($email);
        $conflictingUid = EmailPolicy::findConflictingUid($normalizedEmail, 0, $uidsFinder);

        if ($conflictingUid !== null) {
            throw new EmailAlreadyInUseException($conflictingUid, $normalizedEmail);
        }

        $firstname = trim($firstname);
        $lastname = trim($lastname);
        foreach ([new PersonName(), new SupportedCharacters()] as $nameValidator) {
            if (!$nameValidator->isValid($firstname) || !$nameValidator->isValid($lastname)) {
                throw new InvalidPersonNameException();
            }
        }

        $user = new Episciences_Reviewer();
        $user->setFirstname($firstname);
        $user->setLastname($lastname);
        $user->setEmail($normalizedEmail);
        $user->setUsername($login);
        $user->setPassword($plainPassword);
        $user->setLangueid($lang ?: Episciences_Review::DEFAULT_LANG);
        $user->setTime_registered();
        $user->setValid(1);

        $result = $user->save();
        if ($result === false) {
            throw new RuntimeException(sprintf('Failed to save new CAS reviewer account for email "%s"', $normalizedEmail));
        }
        $user->setUid((int)$result);

        $user->addRole(Episciences_Acl::ROLE_REVIEWER);
        $user->setScreenName($user->getFullName());

        return $user;
    }

    /**
     * Extracts the reviewer identity (names, email, language) from an assignment,
     * whether it points to a temporary account or a real CAS account.
     *
     * @param Episciences_User_Assignment $assignment
     * @return array{isTmp: bool, firstname: string, lastname: string, email: string, lang: ?string, username: string}|null
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public static function getIdentityFromAssignment(Episciences_User_Assignment $assignment): ?array
    {
        if ($assignment->isTmp_user()) {
            $tmp = Episciences_TmpUsersManager::findById($assignment->getUid());
            if (!$tmp) {
                return null;
            }

            return [
                'isTmp'     => true,
                'firstname' => (string) $tmp->getFirstname(),
                'lastname'  => (string) $tmp->getLastname(),
                'email'     => (string) $tmp->getEmail(),
                'lang'      => $tmp->getLangueid(true) ?: null,
                'username'  => '',
            ];
        }

        $reviewer = new Episciences_Reviewer();
        $reviewer->findWithCAS($assignment->getUid());
        if (!$reviewer->getUid()) {
            return null;
        }

        return [
            'isTmp'     => false,
            'firstname' => (string) $reviewer->getFirstname(),
            'lastname'  => (string) $reviewer->getLastname(),
            'email'     => (string) $reviewer->getEmail(),
            'lang'      => $reviewer->getLangueid(true) ?: null,
            'username'  => (string) $reviewer->getUsername(),
        ];
    }

    /**
     * Computes a non-destructive preview of the account that will be used (existing
     * valid CAS account) or created (new login) when accepting on behalf.
     *
     * @param Episciences_User_Assignment $assignment
     * @return array{fullName: string, email: string, mode: string, login: string}|null
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public static function buildAcceptancePreview(Episciences_User_Assignment $assignment): ?array
    {
        $identity = self::getIdentityFromAssignment($assignment);
        if ($identity === null) {
            return null;
        }

        $fullName = trim($identity['firstname'] . ' ' . $identity['lastname']);

        if (!$identity['isTmp']) {
            return ['fullName' => $fullName, 'email' => $identity['email'], 'mode' => 'attach', 'login' => $identity['username']];
        }

        $existing = self::findValidAccountByEmail($identity['email']);
        if ($existing !== null) {
            return ['fullName' => $fullName, 'email' => $identity['email'], 'mode' => 'attach', 'login' => $existing['username']];
        }

        $base  = self::generateLoginBase($identity['firstname'], $identity['lastname'], $identity['email']);
        $login = self::resolveAvailableLogin(
            $base,
            static fn(string $username): bool => self::usernameExists($username)
        );

        return ['fullName' => $fullName, 'email' => $identity['email'], 'mode' => 'create', 'login' => $login];
    }

    /**
     * Resolves (looks up or creates) the real reviewer account that the invitation
     * acceptance will be attached to.
     *
     * @param Episciences_User_Assignment $assignment
     * @param string $preferredLogin Login computed at preview time; used as-is when still
     *                               available to guarantee the modal confirmation is accurate.
     * @return array{user: Episciences_Reviewer, created: bool}|null
     * @throws Exception
     */
    public static function resolveForAcceptance(Episciences_User_Assignment $assignment, string $preferredLogin = ''): ?array
    {
        $identity = self::getIdentityFromAssignment($assignment);
        if ($identity === null) {
            return null;
        }

        if (!$identity['isTmp']) {
            $user = self::attachExistingAccount((int) $assignment->getUid());
            return $user ? ['user' => $user, 'created' => false] : null;
        }

        $existing = self::findValidAccountByEmail($identity['email']);
        if ($existing !== null) {
            $user = self::attachExistingAccount($existing['uid']);
            return $user ? ['user' => $user, 'created' => false] : null;
        }

        $base = self::generateLoginBase($identity['firstname'], $identity['lastname'], $identity['email']);

        // Re-use the login shown in the confirmation modal when it is still free and
        // syntactically valid; recompute otherwise (extremely unlikely race condition).
        $isValidLogin = (bool) preg_match('/^[a-z0-9]+$/D', $preferredLogin) && (new Username())->isValid($preferredLogin);
        $login = ($isValidLogin && !self::usernameExists($preferredLogin))
            ? $preferredLogin
            : self::resolveAvailableLogin(
                $base,
                static fn(string $username): bool => self::usernameExists($username)
            );

        $password = self::generateStrongPassword();

        try {
            $user = self::createReviewerAccount(
                $identity['firstname'],
                $identity['lastname'],
                $identity['email'],
                $identity['lang'],
                $login,
                $password
            );
        } catch (EmailAlreadyInUseException $e) {
            // Someone (including a non-validated account) already holds this address:
            // attach to it instead of creating a duplicate.
            $user = self::attachExistingAccount($e->getUid());
            return $user ? ['user' => $user, 'created' => false] : null;
        }

        return ['user' => $user, 'created' => true];
    }

    /**
     * Sends a password-reset e-mail to a freshly created account so the reviewer
     * can set their own password and access the review.
     *
     * @param Episciences_Reviewer $user
     * @param (callable(array<string, string>): string)|null $urlBuilder application path of a route;
     *        defaults to the view url() helper, available during an MVC dispatch only
     * @return void
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    public static function sendNewAccountPasswordEmail(Episciences_Reviewer $user, ?callable $urlBuilder = null): void
    {
        $token = (new AccountTokenRepository())->issue((int)$user->getUid(), (string)$user->getEmail(), TokenPurpose::ACCOUNT_SETUP);

        $locale = $user->getLangueid(true);

        $template = new Episciences_Mail_Template();
        $template->findByKey(Episciences_Mail_TemplatesManager::TYPE_USER_LOST_PASSWORD);
        $template->loadTranslations();
        $template->setLocale($locale);

        $urlBuilder ??= static fn(array $params): string =>
            Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view->url($params, null, true);
        $url = self::buildAccountSetupUrl(APPLICATION_URL, $urlBuilder, $locale, $token);

        $mail = new Episciences_Mail();
        $mail->addTag(Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK, $url);
        $mail->setFromReview();
        $mail->setTo($user);
        $mail->setSubject($template->getSubject());
        $mail->setTemplate($template->getPath(), $template->getKey() . '.phtml');
        $mail->writeMail();
    }

    /**
     * Link of the account setup e-mail: origin of the application URL + path returned by the URL builder.
     *
     * The path comes from the view url() helper, like the other e-mails: deployments with a journal URL
     * prefix override it to add the prefix. Only the origin (scheme, host, port) of the application URL is
     * kept, so the prefix is not doubled; without a scheme or host, the application URL is used as is.
     *
     * @param string $applicationUrl APPLICATION_URL
     * @param callable(array<string, string>): string $urlBuilder application path of a route
     * @param string $locale
     * @param string $token
     * @return string
     */
    public static function buildAccountSetupUrl(string $applicationUrl, callable $urlBuilder, string $locale, string $token): string
    {
        $parts = parse_url($applicationUrl);
        $origin = is_array($parts) && isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : rtrim($applicationUrl, '/');

        return $origin . $urlBuilder([
            'controller' => 'user',
            'action'     => 'resetpassword',
            'lang'       => $locale,
            'token'      => $token,
        ]);
    }

    /**
     * Transliterates to ASCII, lowercases and keeps only [a-z0-9].
     *
     * @param string $text
     * @return string
     */
    private static function normalize(string $text): string
    {
        $text = Ccsd_Tools::stripAccents($text);
        $text = strtolower($text);

        return (string)preg_replace('/[^a-z0-9]/', '', $text);
    }

    /**
     * Returns one random character from the given non-empty alphabet using a CSPRNG.
     *
     * @param string $alphabet
     * @return string
     * @throws Exception
     */
    private static function randomChar(string $alphabet): string
    {
        return $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
}
