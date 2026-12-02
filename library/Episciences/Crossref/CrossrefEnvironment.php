<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Translation\TranslatorFactory;
use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;
use Zend_Locale;
use Zend_Registry;

/**
 * Crossref settings and runtime context shared by the processes that send DOI deposits
 * (doi:manage console command, queue worker): credentials from config/pwd.json (DOI section)
 * and the context Export::getCrossref() needs outside the web bootstrap.
 */
final class CrossrefEnvironment
{
    /** Crossref login, password and deposit URL are all configured. */
    public static function hasCredentials(): bool
    {
        return self::constant('DOI_LOGIN') !== ''
            && self::constant('DOI_PASSWORD') !== ''
            && self::constant('DOI_API') !== '';
    }

    /**
     * Automatic metadata updates through the crossref_deposit queue (DOI.AUTO_UPDATE_ENABLED in
     * config/pwd.json, off when missing). Read when a paper is queued and again by the worker
     * before each deposit, so turning it off also stops the messages already queued.
     */
    public static function autoUpdateEnabled(): bool
    {
        /** @var mixed $enabled */
        $enabled = defined('DOI_AUTO_UPDATE_ENABLED') ? constant('DOI_AUTO_UPDATE_ENABLED') : false;

        return self::isSwitchOn($enabled);
    }

    /**
     * The value comes from config/pwd.json (its type is not guaranteed): a string "false" must not turn it on.
     */
    private static function isSwitchOn(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public static function createAutoUpdateResolver(): AutoUpdateResolver
    {
        return new AutoUpdateResolver(
            new DbDoiDepositRepository(),
            new DoiDepositGuard(self::legacyPrefixes()),
            self::hasCredentials()
        );
    }

    public static function createSubmissionClient(Client $http, LoggerInterface $logger): CrossrefSubmissionApiClient
    {
        return new CrossrefSubmissionApiClient(
            $http,
            $logger,
            self::constant('DOI_API'),
            self::constant('DOI_TESTAPI'),
            self::constant('DOI_API_QUERY'),
            self::constant('DOI_TESTAPI_QUERY'),
            self::constant('DOI_LOGIN'),
            self::constant('DOI_PASSWORD'),
        );
    }

    public static function createDoiUpdater(CrossrefSubmissionApiClient $crossrefClient, LoggerInterface $logger): DoiUpdater
    {
        return new DoiUpdater(
            $crossrefClient,
            new DbDoiDepositRepository(),
            $logger,
            self::hasCredentials(),
            null,
            new DoiDepositGuard(self::legacyPrefixes())
        );
    }

    /**
     * Former DOI prefixes by journal code (DOI.LEGACY_PREFIXES in config/pwd.json),
     * accepted for metadata updates of the DOIs registered before a prefix change.
     *
     * @return array<array-key, mixed>
     */
    public static function legacyPrefixes(): array
    {
        // The value comes from config/pwd.json: its shape is not guaranteed.
        /** @var mixed $legacyPrefixes */
        $legacyPrefixes = defined('DOI_LEGACY_PREFIXES') ? constant('DOI_LEGACY_PREFIXES') : [];

        return is_array($legacyPrefixes) ? $legacyPrefixes : [];
    }

    /**
     * Registry entries the export views (crossref.phtml and the helpers it calls) read,
     * normally set by the web bootstrap. Call once the autoloader is ready.
     *
     * @throws \Zend_Translate_Exception
     * @throws \Zend_Locale_Exception
     */
    public static function initExportRendering(string $locale = 'en'): void
    {
        $translator = TranslatorFactory::create(APPLICATION_PATH . '/languages', null, $locale);
        $activeLocale = (string) $translator->getAdapter()->getLocale();
        Zend_Registry::set('Zend_Translate', $translator);
        Zend_Registry::set('Zend_Locale', new Zend_Locale($activeLocale));
        Zend_Registry::set('lang', $activeLocale);
    }

    private static function constant(string $name): string
    {
        return defined($name) ? (string) constant($name) : '';
    }
}
