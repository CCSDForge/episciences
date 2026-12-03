<?php

declare(strict_types=1);

use Episciences\Crossref\CrossrefEnvironment;

/**
 * Shared bootstrap of the processes that send Crossref deposits: the doi:manage
 * command and the "crossref_deposit" transport profile (episciences:worker).
 *
 * Journal independent: the worker handles papers of every journal in one process,
 * and Export::getCrossref() reads the journal of the paper it renders.
 */
trait BootstrapsCrossrefEnvironment
{
    private function bootstrapCrossrefEnvironment(): void
    {
        if (!defined('APPLICATION_PATH')) {
            define('APPLICATION_PATH', realpath(__DIR__ . '/../../application'));
        }
        require_once __DIR__ . '/../../public/const.php';
        require_once __DIR__ . '/../../public/bdd_const.php';

        // public/const.php does not define APPLICATION_ENV from the CLI, and
        // defineJournalConstants() only defines APPLICATION_MODULE with an rvcode:
        // the Crossref export (Export::getCrossref()) needs both, always in journal context.
        if (!defined('APPLICATION_ENV')) {
            define('APPLICATION_ENV', getenv('APPLICATION_ENV') ?: 'production');
        }
        if (!defined('APPLICATION_MODULE')) {
            define('APPLICATION_MODULE', 'journal');
        }

        defineProtocol();
        defineSimpleConstants();
        defineSQLTableConstants();
        defineApplicationConstants();
        defineJournalConstants();

        $libraries = [realpath(APPLICATION_PATH . '/../library')];
        set_include_path(implode(PATH_SEPARATOR, array_merge($libraries, [get_include_path()])));
        require_once 'Zend/Application.php';

        // Do NOT call $application->bootstrap() — APPLICATION_MODULE may be undefined
        // (no rvcode) which causes Bootstrap::_initModule() to fail silently.
        $application = new Zend_Application('production', APPLICATION_PATH . '/configs/application.ini');

        $autoloader = Zend_Loader_Autoloader::getInstance();
        $autoloader->setFallbackAutoloader(true);

        $db = Zend_Db::factory('PDO_MYSQL', $application->getOption('resources')['db']['params']);
        Zend_Db_Table::setDefaultAdapter($db);

        Zend_Registry::set('metadataSources', Episciences_Paper_MetaDataSourcesManager::all(false));
        CrossrefEnvironment::initExportRendering('en');
    }
}
