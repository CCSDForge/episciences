<?php

use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Defuse\Crypto\Exception\WrongKeyOrModifiedCiphertextException;
use Defuse\Crypto\Key;
use Episciences\Security\AccessLog;
use Episciences\Tools\Http\Exceptions\FileGetContentsException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use League\CommonMark\CommonMarkConverter;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use League\HTMLToMarkdown\HtmlConverter;
use Symfony\Component\Intl\Exception\MissingResourceException;
use Symfony\Component\Intl\Languages;

class Episciences_Tools
{

    public const DEFAULT_MKDIR_PERMISSIONS = 0770;

    /**
     * Bidirectional mapping between ISO 639-2/T and ISO 639-2/B codes
     */
    private const ISO639_BIDIRECTIONAL_MAP = [
        'alb' => 'sqi', 'sqi' => 'alb', // Albanian
        'arm' => 'hye', 'hye' => 'arm', // Armenian
        'baq' => 'eus', 'eus' => 'baq', // Basque
        'bur' => 'mya', 'mya' => 'bur', // Burmese
        'chi' => 'zho', 'zho' => 'chi', // Chinese
        'cze' => 'ces', 'ces' => 'cze', // Czech
        'dut' => 'nld', 'nld' => 'dut', // Dutch
        'fre' => 'fra', 'fra' => 'fre', // French
        'geo' => 'kat', 'kat' => 'geo', // Georgian
        'ger' => 'deu', 'deu' => 'ger', // German
        'gre' => 'ell', 'ell' => 'gre', // Greek (modern)
        'ice' => 'isl', 'isl' => 'ice', // Icelandic
        'mac' => 'mkd', 'mkd' => 'mac', // Macedonian
        'mao' => 'mri', 'mri' => 'mao', // Maori
        'may' => 'msa', 'msa' => 'may', // Malay
        'per' => 'fas', 'fas' => 'per', // Persian
        'rum' => 'ron', 'ron' => 'rum', // Romanian
        'slo' => 'slk', 'slk' => 'slo', // Slovak
        'tib' => 'bod', 'bod' => 'tib', // Tibetan
        'wel' => 'cym', 'cym' => 'wel', // Welsh
    ];
    public static $bashColors = [
        'red' => "\033[0;31m",
        'blue' => "\033[0;34m",
        'green' => "\033[0;32m",
        'cyan' => "\033[0;36m",
        'purple' => "\033[0;35m",
        'light_gray' => "\033[0;37m",
        'dark_gray' => "\033[1;30m",
        'light_blue' => "\033[1;34m",
        'light_green' => "\033[1;32m",
        'light_cyan' => "\033[1;36m",
        'light_red' => "\033[1;31m",
        'light_purple' => "\033[1;35m",
        'yellow' => "\033[1;33m",
        'bold' => "\033[1m",
        'default' => "\033[0m"
    ];

    public static $latex2utf8 = [
        //cedilla
        "\\c{c}" => 'ç',
        "\\c c" => 'ç',
        //ogonek
        "\\k{a}" => 'ą',
        "\\k a" => 'ą',
        //barred l (l with stroke)
        "\\l{}" => 'ł',
        "\\l " => 'ł',
        //dot under the letter
        "\\d{u}" => 'ụ',
        "\\d u" => 'ụ',
        //ring over the letter (for å there is also the special command \aa)
        "\\r{a}" => 'å',
        "\\r a" => 'å',
        //caron/háček ("v") over the letter
        "\\v{s}" => 'š',
        "\\v s" => 'š',
        "\\v{r}" => 'ř',
        "\\v r" => 'ř',
        // git #270 : (circumflex)
        '\\^a' => 'â',

        // a
        //acute accent
        "\\'{a}" => 'á',
        "\\'a" => 'á',
        // grave accent
        "\\`{a}" => 'à',
        "\\`a" => 'à',
        "\\u{a}" => 'ă',
        "\\u a" => 'ă',
        // a trema
        "\\\"{a}" => 'ä',
        "\\\"a" => 'ä',


        // e
        //grave accent
        "\\`{e}" => 'è',
        "\\`e" => 'è',

        //acute accent
        "\\'{e}" => 'é',
        "\\'e" => 'é',
        //circumflex
        "\\^{e}" => 'ê',
        "\\^e" => 'ê',
        //umlaut, trema or dieresis
        "\\\"{e}" => 'ë',
        "\\\"e" => 'ë',

        // i
        "\\`i" => "ì",

        // o
        //grave accent
        "\\`{o}" => 'ò',
        "\\`o" => 'ò',
        //acute accent
        "\\'{o}" => 'ó',
        "\\'o" => 'ó',
        // c with acute accent (Polish)
        "\\'{c}" => 'ć',
        "\\'c" => 'ć',
        // n with acute accent (Polish)
        "\\'{n}" => 'ń',
        "\\'n" => 'ń',
        // y with acute accent (Czech/Slovak)
        "\\'{y}" => 'ý',
        "\\'y" => 'ý',
        //circumflex
        "\\^{o}" => 'ô',
        "\\^o" => 'ô',
        //umlaut, trema or dieresis
        "\\\"{o}" => 'ö',
        "\\\"o" => 'ö',
        //long Hungarian umlaut (double acute)
        "\\H{o}" => 'ő',
        "\\H o" => 'ő',
        //tilde
        "\\~{o}" => 'õ',
        "\\~o" => 'õ',
        //macron accent (bar over the letter)
        "\\={o}" => 'ō',
        "\\=o" => 'ō',
        //bar under the letter
        "\\b{o}" => 'o',
        "\\b o" => 'o',
        //dot over the letter
        "\\.{o}" => 'ȯ',
        "\\.o" => 'ȯ',
        //breve over the letter
        "\\u{o}" => 'ŏ',
        "\\u o" => 'ŏ',
        //"tie" (inverted u) over the two letters
        "\\t{oo}" => 'o͡o',
        "\\t oo" => 'o͡o',
        //slashed o (o with stroke)
        //"\\o" => 'ø',

        // u
        //long Hungarian umlaut (double acute)
        "\\H{u}" => "ű",
        "\\H u" => "ű",
        //umlaut, trema or dieresis
        "\\\"{u}" => 'ü',
        "\\\"u" => 'ü',

    ];

    public const APPLICATION_OCTET_STREAM = 'application/octet-stream';


    // check if string is a valid sha1 (40 hexadecimal characters)
    public static function isSha1($string): bool
    {
        return (bool)preg_match('/^[0-9a-f]{40}$/i', $string);
    }

    public static function isJson($string): bool
    {
        if (!is_string($string)) {
            return false;
        }
        json_decode($string, true);
        return (json_last_error() === JSON_ERROR_NONE);
    }

    // sort a multidimensional array from its keys
    public static function multi_ksort(&$arr)
    {
        ksort($arr);
        foreach ($arr as &$a) {
            if (is_array($a) && !empty($a)) {
                static::multi_ksort($a);
            }
        }
    }

    public static function filter_multiarray(&$input, $filter = '')
    {
        if (is_array($input)) {
            foreach ($input as $key => &$value) {

                if (!is_array($value) && $value === $filter) {
                    unset($input[$key]);
                }

                if (is_array($value) && count($value)) {
                    static::filter_multiarray($value);
                }

                if (is_array($value) && !count($value)) {
                    unset($input[$key]);
                }
            }
        }

        return $input;
    }

    public static function search_multiarray($array, $search, $keys = []): array
    {
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $sub = static::search_multiarray($value, $search, array_merge($keys, [$key]));
                if (count($sub)) {
                    return $sub;
                }
            } elseif ($value === $search) {
                return array_merge($keys, [$key]);
            }
        }

        return [];
    }

    /**
     * upload form files to specified path
     * @param $path : folder where the files will be stored
     * @param array $replace : if $replace is defined, delete files having the same id before upload
     * @return array
     */
    public static function uploadFiles($path, array $replace = []): array
    {
        $results = [];
        $upload = new Zend_File_Transfer_Adapter_Http();
        $files = $upload->getFileInfo();

        if (count($files) && !is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            trigger_error(sprintf('Upload file failed: directory "%s" was not created', $path));
        }

        foreach ($files as $file => $info) {

            if (!$info['error'] && $info['size']) {

                // delete previous file version (if there is one)
                if (!empty($replace) && array_key_exists($file, $replace) && file_exists($path . $replace[$file])) {
                    unlink($path . $replace[$file]);
                }

                $filename = Ccsd_Tools::cleanFileName($info['name']);
                //rename file
                if (array_key_exists('file_unique_id', $replace) && !empty($replace['file_unique_id'])) {
                    $explode = explode('.', $filename);
                    if (!empty($explode[count($explode) - 1])) {
                        $filename = $replace['file_unique_id'] . '_' . $file . '.' . $explode[count($explode) - 1];
                    }

                }
                $filename = self::filenameRotate($path, $filename);
                // save file
                try {
                    $upload->addFilter('Rename', $path . $filename, $file);
                    $results[$file]['name'] = $filename;
                    $results[$file]['errors'] = (!$upload->receive($file)) ? $upload->getMessages() : null;
                } catch (Zend_File_Transfer_Exception $e) {
                    trigger_error($e->getMessage());
                }
            }
        }
        return $results;
    }

    public static function getLastQuery()
    {
        $profiler = Zend_Db_Table::getDefaultAdapter()->getProfiler();
        if ($profiler->getTotalNumQueries()) {
            $lastQueryProfile = $profiler->getLastQueryProfile();
            $lastQuery = $lastQueryProfile->getQuery();
            $lastQueryParams = $lastQueryProfile->getQueryParams();
            foreach ($lastQueryParams as $param) {
                $lastQuery = substr_replace($lastQuery, "'" . $param . "'", strpos($lastQuery, '?'), 1);
            }
            return ($lastQuery === '') ? "---" : $lastQuery;
        }
        return false;
    }


    public static function getLocale(): ?string
    {
        try {
            return Zend_Registry::get("Zend_Translate")->getLocale();
        } catch (Zend_Exception $e) {
            trigger_error($e->getMessage());
        }

        return null;
    }

    /**
     * @return array
     * @throws Zend_Exception
     */
    public static function getLanguages(): array
    {
        $languages = (Zend_Registry::isRegistered('languages')) ? Zend_Registry::get('languages') : [];
        return array_intersect_key(\Episciences\Locale::getLanguageNames(), array_flip($languages));
    }

    /**
     * @return array
     * @throws Zend_Exception
     */
    public static function getRequiredLanguages(): array
    {
        return array_keys(static::getLanguages());
    }

    /**
     * Write $file in the folder of each language, directly under $path.
     *
     * Language keys are language codes ("en", "pt_BR"), and $file is a single file name: otherwise
     * nothing is written.
     *
     * @param array<int|string, array<string, mixed>> $translations translations, keyed by language code
     * @param string $path folder of the language folders, ending with a slash
     * @param string $file file name
     * @return int|false the number of bytes written, false when nothing was written
     */
    public static function writeTranslations($translations, $path, $file)
    {
        if (!is_dir($path)) {
            return false;
        }

        if (!self::isSingleFileName($file)) {
            AccessLog::denied(AccessLog::UNSAFE_PATH, 'translation_file_name');
            return false;
        }

        static::multi_ksort($translations);
        // Numeric keys are ignored, so that a list does not overwrite the translations
        $langs = array_filter(array_keys($translations), static fn($lang): bool => !is_numeric($lang));

        foreach ($langs as $lang) {
            if (preg_match('/^[a-z]{2,3}(_[A-Z]{2})?\z/', (string)$lang) !== 1) {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'translation_language_format');
                return false;
            }
        }

        foreach ($langs as $lang) {
            if (!is_dir($path . $lang) && !mkdir($concurrentDirectory = $path . $lang) && !is_dir($concurrentDirectory)) {
                trigger_error(sprintf('Write translation failed: directory "%s" was not created', $concurrentDirectory));
                return false;
            }

            if (!self::isFolderUnder($path . $lang, $path)) {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'outside_base_directory');
                return false;
            }
        }

        $totalBytesWritten = 0;
        foreach ($langs as $lang) {
            $filePath = $path . $lang . '/' . $file;
            $result = '<?php' . PHP_EOL . 'return ' . var_export($translations[$lang], true) . ';';

            $target = fopen($filePath, 'wb');
            $bytesWritten = fwrite($target, $result);
            $totalBytesWritten += $bytesWritten;
            fclose($target);

            // The file is read again by the next request: opcache would answer its former content for a while
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($filePath, true);
            }
        }

        return $totalBytesWritten;
    }

    /**
     * Whether $file is the name of a file of the folder it is written in (no folder part).
     */
    private static function isSingleFileName(mixed $file): bool
    {
        return is_string($file)
            && $file !== ''
            && $file !== '.'
            && $file !== '..'
            && strpbrk($file, "/\\\0") === false;
    }

    /**
     * Whether the existing folder $folder resolves to a folder strictly under the existing folder $base.
     */
    private static function isFolderUnder(string $folder, string $base): bool
    {
        $resolvedFolder = realpath($folder);
        $resolvedBase = realpath($base);

        return $resolvedFolder !== false
            && $resolvedBase !== false
            && str_starts_with($resolvedFolder, rtrim($resolvedBase, '/') . '/');
    }

    public static function addTranslations($newTranslations, $path, $file)
    {
        $tmp = static::getTranslations($path, $file);

        foreach ($newTranslations as $lang => $translations) {
            $tmp[$lang] += $translations;
        }

        static::writeTranslations($tmp, $path, $file);
    }

    /**
     * Lit le contenu d'un fichier de traduction
     * Peut filtrer le résultat par langue et par expression régulière
     * @param $file
     * @param null $lang
     * @param bool $pattern
     * @return array
     */
    public static function readTranslation($file, $lang = null, $pattern = false): array
    {
        $res = [];

        if (is_file($file)) {

            try {
                /** @var Zend_Translate_Adapter $translation */
                $translation = new Zend_Translate('array', $file, $lang, ['disableNotices' => true]);
            } catch (Zend_Translate_Exception $e) {
                return $res;
            }

            $list = $translation->getList();

            if (is_array($list)) {

                if ($lang !== null && in_array($lang, $list, true)) {
                    foreach ($translation->getMessages($lang) as $key => $value) {
                        if (!$pattern || preg_match($pattern, $key)) {
                            $res[$key] = $value;
                        }
                    }
                } else if (count($list)) {
                    foreach ($translation->getList() as $l) {
                        foreach ($translation->getMessages($l) as $key => $value) {
                            if (!$pattern || preg_match($pattern, $key)) {
                                $res[$key][$l] = $value;
                            }
                        }
                    }
                }
            }
        }

        return $res;
    }

    /**
     * Charge les traductions du dossier passé en paramètre
     * Si un fichier est passé en paramètre, on ne charge que celui-ci
     * Sinon, on charge tous les fichiers contenus dans le dossier
     * @param $path
     * @param null $file
     * @return mixed
     * @throws Zend_Exception
     */
    public static function loadTranslations($path, $file = null)
    {
        $translator = Zend_Registry::get('Zend_Translate');
        $locale = $translator->getLocale();

        if (is_dir($path)) {
            $langDir = opendir($path);
            while ($lang = readdir($langDir)) {
                // loop through all language folders
                if ($lang !== '.' && $lang !== '..' && $lang !== '.svn' && is_dir($path . $lang)) {
                    $langs[] = $lang;

                    // only fetch translations for specified file
                    if ($file) {
                        if (file_exists($path . $lang . '/' . $file)) {
                            $translator->addTranslation($path . $lang . '/' . $file, $lang);
                        }
                    } // load all translations
                    else {
                        $dir = opendir($path . $lang);
                        while ($file = readdir($dir)) {
                            if ($file !== '.' && $file !== '..' && !is_dir($path . $lang . '/' . $file)) {
                                $translator->addTranslation($path . $lang . '/' . $file, $lang);
                            }
                        }
                    }
                }
            }
        }

        $translator->setLocale($locale);
        return $translator;
    }

    /** return requested translations, in every language
     * @param $path
     * @param string|null $file
     * @param string|bool $pattern
     * @return array
     */
    public static function getTranslations($path, $file = null, $pattern = false): array
    {
        $translations = [];
        if (is_dir($path)) {
            $langDir = opendir($path);
            while ($lang = readdir($langDir)) {
                // loop through all language folders
                if ($lang !== '.' && $lang !== '..' && is_dir($path . $lang)) {

                    // only fetch translations for specified file
                    if ($file) {
                        if (file_exists($path . $lang . '/' . $file)) {
                            $translations[$lang] = self::readTranslation($path . $lang . '/' . $file, $lang, $pattern);
                        }
                    } // fetch translations for all files
                    else {
                        $dir = opendir($path . $lang);
                        $tmp = [];
                        while ($file = readdir($dir)) {
                            if ($file !== '.' && $file !== '..' && !is_dir($path . $lang . '/' . $file)) {
                                $tmp += static::readTranslation($path . $lang . '/' . $file, $lang, $pattern);
                            }
                        }
                        $translations[$lang] = $tmp;
                    }
                }
            }
        }

        return $translations;
    }

    /**
     * Renvoie les traductions qui ne correspondent pas au pattern passé en paramètre
     * Peut scanner tous les fichiers du répertoire, ou chercher celui passé en paramètre
     * @param $path
     * @param $file
     * @param $pattern
     * @return array
     */
    public static function getOtherTranslations($path, $file, $pattern): array
    {

        if (!empty($file) && !preg_match('#(.*).php#', $file)) {
            $file .= '.php';
        }

        $translations = static::getTranslations($path, $file);
        // Filtre les traductions en fonction du pattern
        if (!empty($translations)) {
            foreach (array_keys($translations) as $lang) {
                self::processTranslations($translations[$lang], $lang, $file, $pattern);
            }
        }

        return $translations;
    }

    public static function extension($filename): string
    {
        if (is_file($filename)) {
            $path_info = pathinfo($filename);
            $ext = Ccsd_Tools::ifsetor($path_info['extension'], '');
        } else {
            $ext = substr($filename, (strrpos($filename, '.') + 1));
        }
        return strtolower($ext);
    }


    /**
     * Retourne le type MIME d'une ressource
     * @param string $filename
     * @return string $mime
     */
    public static function getMimeType($filename): string
    {
        if (!is_readable($filename)) {
            trigger_error(sprintf("Unable to read file: %s", $filename), E_USER_WARNING);
            return '';
        }
        $finfo = new finfo(FILEINFO_MIME);
        $mime = $finfo->file($filename);
        if (str_contains($mime, 'zip')) {
            return static::getMimeFileZip($filename);
        }

        if (str_contains($mime, 'htm')) {
            $mime = 'application/octet-stream';
        }
        return $mime;
    }

    public static function getMimeFileZip($filename): string
    {
        $ext = static::extension($filename);
        $mime = null;

        if (in_array($ext, ['odt', 'ott', 'odp', 'otp', 'ods', 'ots', 'sxw'])) {
            $mime = "application/opendocument";
        } elseif (in_array($ext, ['pptx', 'ppsx'])) {
            $mime = "application/vnd.ms-powerpoint";
        } elseif (in_array($ext, ['docx', 'dotx'])) {
            $mime = "application/msword";
        } elseif ($ext === 'xlsx') {
            $mime = "application/vnd.ms-excel";
        } else {
            $mime = "application/zip";
        }

        return $mime;
    }

    /**
     * retourne un nouveau nom de fichier si le nom fourni existe déjà dans le répertoire donné en paramètre
     * @param $dir
     * @param $filename
     * @param string[] $reservedNames names to avoid as well, e.g. files already moved out of the directory
     * @return string|null (NULL en cas d'erreur)
     */
    public static function filenameRotate($dir, $filename, array $reservedNames = [])
    {
        while (is_file($dir . $filename) || in_array($filename, $reservedNames, true)) {
            // Always inject/increment a counter. The previous pattern produced an empty
            // replacement for a name without a trailing "_N" and no extension (e.g. "foo"),
            // leaving the filename unchanged and spinning forever.
            $filename = preg_replace_callback('/(?:_(\d+))?(\.\w+)?$/', static function ($matches) {
                $counter = (isset($matches[1]) && $matches[1] !== '') ? (int)$matches[1] + 1 : 1;
                $ext = $matches[2] ?? '';

                return '_' . $counter . $ext;
            }, $filename, 1);
        }
        return $filename;
    }


    public static function startTimer()
    {
        return microtime(true);
    }

    public static function getTimer($timer, $msg = null, $display = true)
    {
        $time = microtime(true) - $timer;

        $result = "<div>";
        $result .= ($msg) ? $msg . ' : ' : "running time: ";
        $result .= number_format($time, 3);
        $result .= "s</div>";

        if ($display) {
            echo $result;
        }

        return $result;
    }

    /**
     * Curl sur le serveur de requêtes de solr
     *
     * @param string $queryString
     *            requête du type q=docid:19
     * @param string $core
     *            par défaut hal
     * @param string $handler
     *            par défaut select
     * @param boolean $addDefaultFilters
     *            par défaut false
     * @return mixed string boolean du GET ou curl_error()
     * @throws Exception
     * @see /library/Ccsd/Search/Solr/configs/endpoints.ini
     */
    public static function solrCurl(string $queryString, string $core = 'episciences', string $handler = 'select', bool $addDefaultFilters = false)
    {
        if ($addDefaultFilters) {
            //Ajout des filtres par defaut de l'environnement
            $queryString .= Episciences_Search_Solr_Search::getDefaultFiltersAsURL(Episciences_Settings::getConfigFile('solr.episciences.defaultFilters.json'));
        }
        return Ccsd_Tools::solrCurl($queryString, $core, $handler);
    }

    /**
     * @param string $xml_string
     * @param string $path
     * @param bool $force_array
     * @param bool $overwriteLanguageValues
     * @return array|bool|mixed
     */
    public static function xpath($xml_string, $path, $force_array = false, $overwriteLanguageValues = true)
    {
        if (!$xml_string || !$path) {
            return false;
        }

        $out = [];
        $xml = new DOMDocument();

        set_error_handler('\Ccsd\Xml\Exception::HandleXmlError');
        $xml->loadXML($xml_string);
        restore_error_handler();
        $xpath = new DOMXPath($xml);
        foreach (Ccsd_Tools::getNamespaces($xml->documentElement) as $id => $ns) {
            $xpath->registerNamespace($id, $ns);
        }

        foreach ($xpath->query($path) as $entry) {
            $lang = $entry->getAttribute('xml:lang');
            if ($lang) {
                if (!$overwriteLanguageValues) {
                    // eg multiple keywords with the same language
                    $out[][$lang] = $entry->nodeValue;
                } else {
                    $out[$lang] = $entry->nodeValue;
                }
            } else {
                $out[] = $entry->nodeValue;
            }
        }

        if ($force_array) {
            return $out;
        }

        switch (count($out)) {
            case 0:
                return false;
            case 1:
                return array_shift($out);
            default:
                return $out;
        }

    }

    public static function getTitleFromIndexedPaper($doc, $locale)
    {
        if (array_key_exists($locale . '_paper_title_t', $doc)) {
            $title = $doc[$locale . '_paper_title_t'];
        } elseif (array_key_exists('language_s', $doc) && array_key_exists($doc['language_s'] . '_paper_title_t', $doc)) {
            $title = $doc[$doc['language_s'] . '_paper_title_t'];
        } elseif (is_array($doc['paper_title_t'])) {
            $title = $doc['paper_title_t'][0];
        } else {
            $title = $doc['paper_title_t'];
        }


        return static::decodeLatex($title);
    }

    /**
     * @param $doc
     * @param $locale
     * @return array|string|string[]
     */
    public static function getAbstractFromIndexedPaper($doc, $locale)
    {
        $abstractInLocale = $locale . '_abstract_t';

        if (array_key_exists('language_s', $doc)) {
            $documentLocale = $doc['language_s'];
            $abstractInDocumentLocale = $documentLocale . '_abstract_t';
        } else {
            $documentLocale = '';
            $abstractInDocumentLocale = '';
        }

        if (array_key_exists('abstract_t', $doc)) {
            $documentAbstract = $doc['abstract_t'];
        } else {
            $documentAbstract = '';
        }

        if (array_key_exists($abstractInLocale, $doc)) {
            $abstract = $doc[$abstractInLocale];
        } elseif ($abstractInDocumentLocale !== '' && array_key_exists($abstractInDocumentLocale, $doc)) {
            $abstract = $doc[$abstractInDocumentLocale];
        } elseif ($documentAbstract !== '') {
            if (is_array($documentAbstract)) {
                $abstract = $documentAbstract[0];
            } else {
                $abstract = $documentAbstract;
            }

        } else {
            return ''; // mission failed
        }
        return static::decodeLatex($abstract);
    }

    public static function getSectionFromIndexedPaper($doc, $locale)
    {
        if (array_key_exists($locale . '_section_title_t', $doc)) {
            $abstract = $doc[$locale . '_section_title_t'];

        } elseif (isset($doc['language_s']) && array_key_exists($doc['language_s'] . '_section_title_t', $doc)) {
            $abstract = $doc[$doc['language_s'] . '_section_title_t'];

        } elseif (array_key_exists('section_title_t', $doc)) {

            if (is_array($doc['section_title_t'])) {
                $abstract = $doc['section_title_t'][0];
            } else {
                $abstract = $doc['section_title_t'];
            }

        } else {
            $abstract = null;
        }

        return $abstract;
    }

    public static function addDateInterval($date, $interval, $format = 'Y-m-d')
    {
        $result = date_create($date);
        // date_create() returns false on an invalid date; date_add(false, ...) is a TypeError.
        if ($result === false) {
            return '';
        }
        date_add($result, date_interval_create_from_date_string($interval));
        return date_format($result, $format);
    }

    public static function isValidDate($date, $format): bool
    {
        // '!': fields missing from the format (e.g. the day in 'Y-m') are reset instead of taken from the
        // current date, which turned 2024-06 into 2024-07-01 on the 31st and made the check fail
        $d = DateTime::createFromFormat('!' . $format, $date);
        return $d && $d->format($format) === $date;
    }

    public static function isValidSQLDate($datestring): bool
    {
        return static::isValidDate($datestring, 'Y-m-d');
    }

    public static function isValidSQLDateTime($datestring): bool
    {
        return static::isValidDate($datestring, 'Y-m-d H:i:s');
    }


    public static function getValidSQLDate($datestring)
    {
        $result = null;
        if (static::isValidSQLDate($datestring)) {
            $result = $datestring;
        } elseif (static::isValidDate($datestring, 'Y-m')) {
            $result = $datestring . '-01';
        } elseif (static::isValidDate($datestring, 'Y')) {
            $result = $datestring . '-01-01';
        }
        return $result;
    }

    /**
     * @param $datestring
     * @return mixed|string|null
     */
    public static function getValidSQLDateTime($datestring)
    {
        $result = null;
        if (static::isValidSQLDateTime($datestring)) {
            $result = $datestring;
        } elseif ($datestring = static::getValidSQLDate($datestring)) {
            $result = $datestring . ' 00:00:00';
        }
        return $result;
    }

    public static function formatUser($firstname = "", $lastname = "", $civ = ""): string
    {

        $name = (($civ && is_string($civ)) ? $civ . " " : "");
        $name .= (($firstname && is_string($firstname)) ? ucfirst(mb_strtolower($firstname, 'UTF-8')) . " " : "");
        $name .= (($lastname && is_string($lastname)) ? ucfirst(mb_strtolower($lastname, 'UTF-8')) : "");

        return trim($name);
    }

    /** Elements kept in repository descriptions */
    private const SAFE_DESCRIPTION_ELEMENTS = [
        'a', 'b', 'blockquote', 'br', 'code', 'em', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'li', 'ol',
        'p', 'pre', 's', 'span', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'th', 'thead', 'tr', 'u', 'ul',
    ];

    /** Known HTML elements that are removed from repository descriptions */
    private const DROPPED_DESCRIPTION_ELEMENTS = [
        'script', 'style', 'img', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button', 'link',
        'meta', 'div', 'font', 'center', 'video', 'audio', 'base', 'frame', 'frameset', 'textarea', 'select',
    ];

    public static function decodeLatex($string, $preserveLineBreaks = false): string
    {
        return self::decodeAmpersand(self::latexToUtf8((string)$string, (bool)$preserveLineBreaks));
    }

    /**
     * Replace LaTeX sequences by UTF-8 characters and, optionally, line breaks by <br />
     */
    private static function latexToUtf8(string $string, bool $preserveLineBreaks): string
    {
        $result = str_replace(array_keys(static::$latex2utf8), array_values(static::$latex2utf8), $string);

        if ($preserveLineBreaks) {
            // First handle double line breaks (clear paragraph breaks)
            $result = preg_replace('/\n\s*\n/', '<br /><br />', $result);

            // Then handle single line breaks more intelligently:
            // Convert single line breaks to <br> EXCEPT when they appear to be text wrapping

            // Text wrapping patterns (convert to spaces):
            // 1. Line breaks after short words (articles, prepositions, conjunctions)
            $result = preg_replace('/(\b\w{1,3})\s*\n/', '$1 ', $result);
            // 2. Line breaks in the middle of sentences (not after punctuation)
            $result = preg_replace('/([^.!?:;])\s*\n(?!\s*[-*•])/', '$1 ', $result);

            // Convert remaining single line breaks to <br> (intentional paragraph breaks)
            $result = preg_replace('/\n/', '<br />', $result);
        }

        return $result;
    }

    /**
     * Decode a repository description (abstract) and return HTML that is safe to print unescaped.
     *
     * Descriptions are plain text or light HTML supplied by the depositor: line breaks are kept,
     * links are limited to http(s) and the markup is reduced to a restricted allow-list
     * (no script, no image, no attribute except a.href).
     * A "<" that does not start a known HTML tag (e.g. "n<m and m>k") is plain text and is kept.
     */
    public static function decodeLatexToSafeHtml(string $text): string
    {
        static $purifier = null;

        if ($purifier === null) {
            $purifier = new Episciences_HTMLPurifier([
                'HTML.AllowedElements' => self::SAFE_DESCRIPTION_ELEMENTS,
                'HTML.AllowedAttributes' => ['a.href'],
                'URI.AllowedSchemes' => Episciences_HTMLPurifier::$URI_ALLOWED_SCHEMES,
            ]);
        }

        // No decodeAmpersand() here: the purifier handles entities itself, a second decoding would alter the text
        $knownTags = implode('|', array_merge(self::SAFE_DESCRIPTION_ELEMENTS, self::DROPPED_DESCRIPTION_ELEMENTS));
        $text = preg_replace('#<(?!/?(?:' . $knownTags . ')(?:\s[^<>]*)?/?>)#i', '&lt;', $text) ?? $text;

        return $purifier->purifyHtml(self::latexToUtf8($text, true));
    }

    /**
     * Name of a language in the interface language ("fr" displayed as
     * "Français" in French, "French" in English), for metadata language labels.
     * Accepts ISO 639-1 and 639-2/3 codes, optionally followed by a script or
     * region subtag ("fr-CA", "pt_BR"); an unknown code is returned as is.
     *
     * @param string|null $langCode e.g. 'fr', 'eng', 'fr-CA'
     * @param string|null $displayLocale defaults to the interface language
     */
    public static function getLanguageName(?string $langCode, ?string $displayLocale = null): string
    {
        $subtags = explode('_', str_replace('-', '_', trim((string)$langCode)));
        $code = strtolower(array_shift($subtags));

        if ($code === '') {
            return '';
        }

        $displayLocale ??= self::getLocale();

        try {
            if (Languages::exists($code)) {
                // Symfony names known variants ("français canadien") and falls back to the base language otherwise
                $name = Languages::getName(self::normalizeLanguageTag($code, $subtags), $displayLocale);
            } elseif (Languages::alpha3CodeExists($code)) {
                $name = Languages::getAlpha3Name($code, $displayLocale);
            } else {
                return (string)$langCode;
            }
        } catch (MissingResourceException $e) {
            return (string)$langCode;
        }

        return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    /**
     * ICU form of a language tag: script in title case, region in upper case ("zh_Hant", "fr_CA").
     *
     * @param string[] $subtags
     */
    private static function normalizeLanguageTag(string $language, array $subtags): string
    {
        foreach (array_filter($subtags, static fn(string $subtag): bool => $subtag !== '') as $subtag) {
            $language .= '_' . (strlen($subtag) === 4 ? ucfirst(strtolower($subtag)) : strtoupper($subtag));
        }

        return $language;
    }

    /**
     * Check if a language code represents a right-to-left language
     *
     * @param string|null $langCode Language code (e.g., 'ar', 'he', 'fa')
     * @return bool True if the language is RTL, false otherwise
     */
    public static function isRtlLanguage(?string $langCode): bool
    {
        if (empty($langCode)) {
            return false;
        }

        $rtlLanguages = ['ar', 'he', 'fa', 'ur', 'ps', 'syr', 'dv', 'ku', 'yi', 'arc'];
        return in_array(strtolower(trim($langCode)), $rtlLanguages, true);
    }

    // check if an url begins with http:// or https://. if not, add http at the beginning of the string.
    public static function checkUrl($url): string
    {
        if (!preg_match("#^http(s*)://#", $url)) {
            $url = 'http://' . $url;
        }
        return $url;
    }

    /**
     * recursively delete a folder and its content
     * @param $directory : directory to be deleted
     * @return bool: true on success or false on failure
     */
    public static function deleteDir($directory): bool
    {
        if (!file_exists($directory)) {
            return false;
        }

        foreach (glob("{$directory}/*") as $file) {
            if (is_dir($file)) {
                static::deleteDir($file);
            } else {
                unlink($file);
            }
        }
        return rmdir($directory);
    }

    /**
     * return a translation from a set of translations, given a set of preferred lang
     * @param $translations
     * @param $preferred
     * @param bool $forceResult
     * @return string
     */
    public static function getTranslation($translations, $preferred, $forceResult = true)
    {
        $result = null;

        if (!is_array($translations)) {
            $translations = [$translations];
        }
        if (!is_array($preferred)) {
            $preferred = [$preferred];
        }

        foreach ($preferred as $lang) {
            if (array_key_exists($lang, $translations)) {
                $result = $translations[$lang];
                break;
            }
        }

        if (!$result && $forceResult) {
            $result = array_shift($translations);
        }

        return $result;
    }

    /**
     * Spécifie l'en-tête HTTP string lors de l'envoi des fichiers HTML
     * @param string $str
     * @param int $responseCode
     * @param bool $replace
     */

    public static function header(string $str, int $responseCode = 0, bool $replace = true): void
    {
        header($str, $replace, $responseCode);
    }


    /**
     * see preg_mach_all : http://php.net/manual/fr/function.preg-match-all.php
     * Extract all matches for a given regex pattern within a string.
     *
     * @param string $pattern A valid regular expression (including delimiters).
     * @param string $subject The string to search in.
     * @return array           An array of matched substrings; empty if none found or invalid regex.
     */
    public static function extractPattern(string $pattern, string $subject): array
    {
        if ($pattern === '' || $subject === '') {
            return [];
        }

        $matches = [];
        try {
            // Run the regex and capture matches
            if (preg_match_all($pattern, $subject, $matches)) {
                return $matches[0] ?? [];
            }
        } catch (\Throwable $e) {
            Episciences_View_Helper_Log::log($e->getMessage());
        }

        return [];
    }


    /**
     * Retourne les données pour un Datatable :
     * La source de données principale utilisée pour un DataTable doit toujours être un tableau
     * Chaque élément de ce tableau définira une ligne à afficher.
     * N.B . Il est fortement recommandé, pour des raisons de sécurité, de convertir le paramètre "draw" en entier,
     *       plutôt que de simplement rappeler au client ce qu'il a envoyé dans le paramètre draw,
     *       afin d'éviter les attaques XSS (Cross Site Scripting)
     * @param string $tbody
     * @param int $draw : Le compteur de dessin.
     * @param int $recordsTotal : Nombre total d'enregistrements avant filtrage
     * @param int $recordsFiltred : Nombre total d'enregistrements, après filtrage
     * @return false|string
     */
    public static function getDataTableData(string $tbody = '', int $draw = 1, int $recordsTotal = 0, int $recordsFiltred = 0)
    {
        // Les données à afficher dans la table
        /** @var string[] $data */
        $data = [];

        if ($tbody !== '') {
            /** @var string $tbody */
            $tbody = Ccsd_Tools::spaces2Space(preg_replace("/\\t(\\r)?/i", " ", $tbody));
            $tbody = mb_convert_encoding($tbody, 'UTF-8');

            $matches_tr = self::extractPattern('#<tr[^>]*>(.*?)</tr>#is', $tbody);

            foreach ($matches_tr as $td) {
                $data[] = self::extractPattern('#<td[^>]*>(.*?)</td>#is', $td);
            }
        }

        return json_encode(
            [
                'draw' => $draw,
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltred,
                'data' => $data
            ]
        );

    }

    /**
     * Returns the "<column> <direction>" strings to sort a DataTables query.
     * Columns are taken from the given whitelist; the direction is restricted to ASC or DESC.
     * @param mixed $requestOrder DataTables "order" parameter (list of ['column' => index, 'dir' => direction]);
     *                            any other value gives no order
     * @param array<int|string, string|list<string>> $columns column index => column name(s)
     * @return list<string>
     */
    public static function dataTableOrder(mixed $requestOrder = [], array $columns = []): array
    {
        $order = [];
        if (!is_array($requestOrder)) {
            return $order;
        }
        foreach ($requestOrder as $columnOrder) {
            if (!is_array($columnOrder) || !isset($columnOrder['column']) || !is_scalar($columnOrder['column'])) {
                continue;
            }
            $column = (string)$columnOrder['column'];
            if (empty($columns[$column])) {
                continue;
            }
            $direction = self::dataTableDirection($columnOrder['dir'] ?? null);
            foreach ((array)$columns[$column] as $value) {
                $order[] = $value . ' ' . $direction;
            }
        }
        return $order;
    }

    /**
     * DataTables draw counter sent back to the table: the posted value when it is a non-negative integer, 1 otherwise.
     */
    public static function dataTableDraw(mixed $draw): int
    {
        $value = filter_var($draw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $value === false ? 1 : $value;
    }

    /**
     * Normalizes a DataTables sort direction: ASC or DESC, ASC for any other value.
     */
    private static function dataTableDirection(mixed $direction): string
    {
        $direction = is_string($direction) ? strtoupper($direction) : '';
        return $direction === 'DESC' ? 'DESC' : 'ASC';
    }

    /**
     * Normalize text for HTML display by converting tabs and 4+ spaces to non‑breaking spaces and preserving line breaks.
     */
    public static function formatText(?string $text = null): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $htmlTab = '&nbsp;&nbsp;&nbsp;&nbsp;';

        $formatted = str_replace("\t", $htmlTab, $text);
        $formatted = preg_replace('/ {4,}/', $htmlTab, $formatted);

        return nl2br($formatted);
    }


    /**
     * Compare les deux tableaux + Calcule l'intersection et la différence entre eux
     * @param array $tab1
     * @param array $tab2
     * @return array
     */
    public static function checkArrayEquality(array $tab1, array $tab2): array
    {

        $result = ['equality' => false, 'arrayDiff' => [], 'arrayIntersect' => []];

        $arrayIntersectTab1 = array_intersect($tab1, $tab2);
        $arrayIntersectTab2 = array_intersect($tab2, $tab1);

        if ($tab1 === $arrayIntersectTab1 && $tab2 === $arrayIntersectTab2) { //$tab1 === $tab2
            $result['equality'] = true;
        }

        $result['arrayDiff'][0] = array_diff($tab1, $arrayIntersectTab1);
        $result['arrayDiff'][1] = array_diff($tab2, $arrayIntersectTab2);
        $result['arrayIntersect'] = $arrayIntersectTab1;

        return $result;
    }

    /**
     * @param array $filesList
     * @param string $source
     * @param string $dest
     * @param bool $storeDestinationPathInSession
     * @return bool
     */
    public static function cpFiles(
        array  $filesList,
        string $source,
        string $dest,
        bool   $storeDestinationPathInSession = false
    ): bool
    {

        $nbFilesNotCopied = 0;

        self::recursiveMkdir($dest);

        if ($storeDestinationPathInSession) {
            Episciences_Auth::setCurrentAttachmentsPathInSession($dest);
        }


        foreach ($filesList as $file) {
            if (!copy($source . $file, $dest . $file)) {
                trigger_error('FAILED_TO_COPY_FILE_ERROR: ' . $file . '( SOURCE: ' . $source . ', DESTINATION: ' . $dest . ' )');
                $nbFilesNotCopied++;
            }
        }

        return $nbFilesNotCopied !== count($filesList); // return true if all files were copied

    }

    /**
     * Enlève les traces d'un login
     * @param string $body
     * @return string|string[]|null
     */
    public static function cleanBody(string $body = '')
    {
        return preg_replace('#<span class="username">(.*)<\/span>#', '', $body);
    }

    /**
     * @param array $arr
     * @return int|string|null
     * @deprecated use php 7.4 native function array_key_first
     */
    public static function epi_array_key_first(array $arr)
    {
        if (function_exists('array_key_first')) {
            return array_key_first($arr);
        }

        foreach ($arr as $key => $unused) {
            return $key;
        }

        return NULL;
    }

    /**
     * formats the file sizes
     * @param $bytes
     * @param int $precision
     * @return string
     */
    public static function toHumanReadable($bytes, $precision = 2): string
    {
        if ($bytes === 0) {
            return "0.00 B";
        }

        $unit = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $e = floor(log($bytes, 1024));

        return round($bytes / (1024 ** $e), $precision) . ' ' . $unit[$e];
    }

    /**
     * build attached files description
     * @param array|string[] $extensions
     * @param string $additionalDescription : additional description
     * @param bool $forceAdditionalTranslation [true: translate also $additionalDescription]
     * @return string
     */
    public static function buildAttachedFilesDescription(array $extensions = ALLOWED_EXTENSIONS, string $additionalDescription = '', bool $forceAdditionalTranslation = false): string
    {

        $implode_extensions = implode(', ', $extensions);

        try {
            $translator = Zend_Registry::get('Zend_Translate');
            $additionalDescription = $forceAdditionalTranslation ? $translator->translate($additionalDescription) : $additionalDescription;
            $description = $translator->translate('Extensions autorisées : ') . $implode_extensions . $additionalDescription;
            $description .= '<br>';
            $description .= $translator->translate('Taille maximale des fichiers que vous pouvez télécharger');
            $description .= $translator->translate(' :');
            return ($description . ' <strong>' . self::toHumanReadable(MAX_FILE_SIZE) . '</strong>');

        } catch (Zend_Exception $e) {
            trigger_error('ZEND_TRANSLATE_EXCEPTION: ' . $e->getMessage());
        }
        return $additionalDescription;
    }

    /**
     * @param string $mail
     * @return array
     */
    public static function postMailValidation(string $mail)
    {
        $result = [];
        $tmp = html_entity_decode(trim($mail));
        $tmp = explode(' ', $tmp);
        $email = array_pop($tmp);
        $result['email'] = str_replace(['<', '>'], '', $email);
        $result['name'] = (!empty($tmp)) ? implode(' ', $tmp) : null;
        return $result;
    }

    /**
     *  Supprime les éléments (chaines vides) d'un tableau
     * @param array $attachments
     * @return array
     */
    public static function arrayFilterEmptyValues(array $attachments): array
    {
        return array_filter($attachments, static function ($value) {
            return '' !== $value;
        });
    }

    /**
     * Link to a file of the temporary versions, stored by paper (see FileController::tmpAction()). The file name is
     * a path segment: encoded, a "#", "?" or "%" in it does not break the link. Not HTML-escaped.
     */
    public static function buildTmpFileUrl(int $paperId, string $fileName): string
    {
        return '/tmp_files/' . $paperId . '/' . rawurlencode($fileName);
    }

    /**
     * Construit les liens vers les fichiers joints à une réponse avec une version temporaire
     * @param array $domElements
     * @return string
     */
    public static function buildHtmlTmpDocUrls(array $domElements): string
    {
        $text = '';
        /** @var DOMElement $firstElement */
        $firstElement = $domElements[0];
        try {
            $paper = Episciences_PapersManager::get($firstElement->nodeValue, false);

        } catch (Zend_Db_Statement_Exception $e) {
            trigger_error('(Zend_Db_Statement_Exception: ' . $e->getMessage());
            return $text;
        }

        if (!$paper->isTmp()) { //  reverification
            return $text;
        }

        try {
            $translator = Zend_Registry::get('Zend_Translate');
            $fileExp = $translator->translate('Fichier');
        } catch (Zend_Exception $e) {
            $fileExp = 'Fichier';
            trigger_error(sprintf('Expression "%s" was not translated: %s', $fileExp, $e->getMessage()));
        }

        $paperId = (string)$paper->getPaperid();

        $identifier = $paper->getIdentifier();
        // Extract file(s) name
        $subStr = substr($identifier, (strlen($paperId) + 1));

        try {
            $result = !self::isJson($subStr) ? (array)$subStr : json_decode($subStr, true, 512, JSON_THROW_ON_ERROR);
            $result = self::arrayFilterEmptyValues($result);
        } catch (JsonException $e) {
            $result = [];
            trigger_error($e->getMessage());
        }

        // Answering a revision request with a tmp version may be done without any file
        if (empty($result)) {
            return $text;
        }

        foreach ($result as $index => $fileName) {
            $href = self::buildTmpFileUrl((int)$paperId, (string)$fileName);
            $text .= '<a target="_blank" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">';
            $text .= $fileExp . ' ' . ($index + 1) . ' > ' . htmlspecialchars($fileName, ENT_QUOTES, 'UTF-8');
            $text .= '</a>';
            $text .= '</br>';
        }

        return $text;
    }

    /**
     * Convert to bytes (from human readable size)
     * @param string $humanReadableVal
     * @return int
     * @throws Exception
     */
    public static function convertToBytes(string $humanReadableVal): int
    {
        $humanReadableVal = trim($humanReadableVal);

        if ($humanReadableVal === '') {
            throw new InvalidArgumentException('Empty value');
        }

        $unitMap = [
            'b' => 0, 'k' => 1, 'm' => 2,
            'g' => 3, 't' => 4, 'p' => 5, 'e' => 6,
        ];

        $lastChar = strtolower($humanReadableVal[strlen($humanReadableVal) - 1]);

        if (ctype_digit($lastChar)) {
            return (int)$humanReadableVal;
        }

        $val = (int)$humanReadableVal;

        if ($val < 0) {
            throw new InvalidArgumentException('Negative value');
        }

        if (!isset($unitMap[$lastChar])) {
            throw new Exception('Conversion from { ' . $lastChar . ' } to { bytes } is not available.');
        }

        return $val * (1024 ** $unitMap[$lastChar]);
    }

    public static function convertToCamelCase(string $string, string $separator = '_', bool $capitalizeFirstCharacter = false, string $stringToRemove = '')
    {

        if ($stringToRemove !== '') {
            $string = str_replace($stringToRemove, '', $string);
        }

        if (self::isInUppercase($string, $separator)) {
            $string = strtolower($string);
        }

        $str = str_replace($separator, '', ucwords($string, $separator));

        if (!$capitalizeFirstCharacter) {
            $str = lcfirst($str);
        }


        return $str;
    }

    /**
     * @param string $authorString
     * @param bool $protectLatex
     * @return string
     */
    public static function reformatOaiDcAuthor(string $authorString, bool $protectLatex = false): string
    {
        $fistname = '';
        $lastname = '';

        $authAsArray = explode(',', $authorString);

        if (!empty($authAsArray[1])) {
            $fistname = trim($authAsArray[1]);
        }

        if (!empty($authAsArray[0])) {
            $lastname = trim($authAsArray[0]);
        }

        if ($protectLatex) {
            $fistname = Ccsd_Tools::protectLatex($fistname);
            $lastname = Ccsd_Tools::protectLatex($lastname);
        }

        return sprintf("%s %s", $fistname, $lastname);
    }

    /**
     * Reset mb_internal_encoding to server selection
     * @see https://developer.wordpress.org/reference/functions/mbstring_binary_safe_encoding/
     */
    public static function resetMbstringEncoding()
    {
        self::mbstringBinarySafeEncoding(true);
    }

    /**
     * Set mb_internal_encoding to safe encoding for curl
     * mbstring.func_overload is enabled and body length is calculated incorrectly.
     * @see https://developer.wordpress.org/reference/functions/mbstring_binary_safe_encoding/
     * @param false $reset
     */
    public static function mbstringBinarySafeEncoding($reset = false)
    {
        static $encodings = [];
        static $overloaded = null;

        if (is_null($overloaded)) {
            $overloaded = function_exists('mb_internal_encoding') && (ini_get('mbstring.func_overload') & 2);
        }

        if (false === $overloaded) {
            return;
        }

        if (!$reset) {
            $encoding = mb_internal_encoding();
            $encodings[] = $encoding;
            mb_internal_encoding('ISO-8859-1');
        }

        if ($reset && $encodings) {
            $encoding = array_pop($encodings);
            mb_internal_encoding($encoding);
        }
    }

    /**
     *
     * Check if string is a valid ROR identifier (Research Organization Registry)
     * @param $string
     * @return bool
     */
    public static function isRorIdentifier($string): bool
    {
        $pattern = '/^((https?:\/\/)?ror\.org\/)?([A-Za-z0-9]){9}$/i';
        return (bool)preg_match($pattern, $string);
    }


    /**
     * @param string $url
     * @param array $options
     * @return false|array|string
     * @throws GuzzleException
     */

    public static function callApi(string $url, array $options = [])
    {

        $result = false;

        $jsonMimeType = 'application/json';

        if (empty($options)) {
            $options['headers'] = ['Content-type' => $jsonMimeType];
        }

        $client = new Client($options);

        try {
            $response = $client->get($url);

            if (isset($options['headers']['Content-type']) && $options['headers']['Content-type'] === $jsonMimeType) {

                try {
                    $result = json_decode($response->getBody()->getContents(), true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    trigger_error($e->getMessage());
                }

            } else {
                $result = $response->getBody()->getContents();
            }


        } catch (GuzzleException $e) {

            if ($e->getCode() !== 404) {
                throw $e;
            }
        }

        return $result;

    }

    /**
     * @param array|null $input
     * @param int $type
     * @param int $options
     * @return array|null
     */

    public static function arrayFilterString(array $input = null, int $type = FILTER_DEFAULT, int $options = FILTER_FLAG_NO_ENCODE_QUOTES): ?array
    {

        if (empty($input)) {
            return null;
        }

        $tmp = [];

        foreach ($input as $value) {

            $value = filter_var(trim($value), $type, $options);

            if (!$value || in_array($value, $tmp, true)) {
                continue;
            }

            $tmp[] = $value;
        }

        return !empty($tmp) ? $tmp : null;
    }

    /**
     * Remove accents from a string by converting accented characters to their base form
     *
     * Uses Unicode normalization (NFD) to decompose characters and then removes diacritical marks.
     * Falls back to transliteration if Normalizer is not available.
     *
     * @param string $str The string to process
     * @return string The string with accents removed
     */
    public static function replaceAccents(string $str): string
    {
        if (empty($str)) {
            return $str;
        }

        // Method 1: Use Normalizer if available (most efficient and comprehensive)
        if (class_exists('Normalizer')) {
            // Normalize to NFD (decomposed form) and remove combining diacritical marks
            $normalized = Normalizer::normalize($str, Normalizer::FORM_D);
            if ($normalized !== false) {
                // Remove combining diacritical marks (Unicode category Mn)
                return preg_replace('/\p{Mn}/u', '', $normalized);
            }
        }

        // Method 2: Use iconv transliteration (fallback)
        if (function_exists('iconv')) {
            $result = iconv('UTF-8', 'ASCII//TRANSLIT', $str);
            if ($result !== false) {
                // Clean up any remaining unwanted characters from transliteration
                return preg_replace('/[\'`"^~]/', '', $result);
            }
        }

        // Method 3: Legacy fallback using htmlentities (original method)
        $str = htmlentities($str, ENT_COMPAT, "UTF-8");
        $str = preg_replace('/&([a-zA-Z])(uml|acute|grave|circ|tilde|ring|slash);/', '$1', $str);
        return html_entity_decode($str);
    }

    /**
     * @deprecated Use replaceAccents() instead
     */
    public static function replace_accents($str): string
    {
        trigger_error('replace_accents() is deprecated. Use replaceAccents() instead.', E_USER_DEPRECATED);
        return self::replaceAccents($str);
    }

    /**
     * @param $html
     * @param array $allowedElements
     * @return string
     */

    public static function epi_html_decode($html, array $allowedElements = ['HTML.AllowedElements' => ['p', 'b', 'u', 'i', 'a', 'strong', 'em', 'span', 'br']]): string
    {
        if (empty($html)) {
            return '';
        }
        return (new Episciences_HTMLPurifier($allowedElements))->purifyHtml(html_entity_decode($html, ENT_QUOTES, ENCODING_TYPE));

    }

    /**
     * @param $string
     * @param string $separator
     * @return bool
     */
    public static function isInUppercase($string, string $separator = '_'): bool
    {

        $latestSubString = '';


        foreach (explode($separator, $string) as $str) {

            $latestSubString = $str;

            if (ctype_lower($str)) {
                return false;
            }
        }

        return ctype_upper($latestSubString);


    }

    public static function translateToICU(string $string): string
    {
        if ($string === 'en' || $string === 'eng') {
            return 'en_GB';
        } elseif ($string === 'fr' || $string === 'fra') {
            return 'fr_FR';
        } elseif ($string === 'de') {
            return 'de_DE';
        } elseif ($string === 'it') {
            return 'it_IT';
        } elseif ($string === 'es') {
            return 'es_ES';
        }
        return '';
    }

    /**
     * @param string $plainText
     * @param Key $key
     * @return string
     * @throws EnvironmentIsBrokenException
     */
    public static function encryptWithKey(string $plainText, key $key): string
    {
        return Crypto::encrypt($plainText, $key);
    }

    /**
     * @param string $cipherText
     * @param Key $key
     * @return string
     * @throws EnvironmentIsBrokenException
     * @throws WrongKeyOrModifiedCiphertextException
     */
    public static function decryptWithKey(string $cipherText, Key $key): string
    {
        return Crypto::decrypt($cipherText, $key);

    }


    /**
     * @param string $plainText
     * @return string
     * @throws EnvironmentIsBrokenException
     * @throws JsonException
     * @throws Zend_Exception
     * @throws \Defuse\Crypto\Exception\BadFormatException
     */
    public static function encrypt(string $plainText): string
    {

        $cipherText = '';
        $path = Episciences_Review::getCryptoFile();

        if (!empty($path)) {

            $cryptoFile = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            if (array_key_exists('key', $cryptoFile)) {
                $sKey = $cryptoFile['key'];
                $cipherText = Episciences_Tools::encryptWithKey($plainText, Defuse\Crypto\Key::loadFromAsciiSafeString($sKey));
            }


        } else {
            throw new Zend_Exception('Fatal error: missing file: ' . $path);
        }

        return $cipherText;

    }

    /**
     * @param string $string
     * @return string
     */
    public static function getMastodonUrl(string $string): string
    {
        $explode = self::getMastodonSeparatedInfo($string);
        return "https://" . $explode[2] . "/@" . $explode[1];
    }

    public static function getBlueskyUrl(string $socialMedia): string
    {
        if (str_starts_with($socialMedia, 'https://bsky.app/profile/')) {
            return $socialMedia;
        }
        $socialMedia = str_replace('@', '', $socialMedia);
        return 'https://bsky.app/profile/' . $socialMedia;
    }

    /**
     * @param string $string
     * @return array
     */
    public static function getMastodonSeparatedInfo(string $string): array
    {
        return explode('@', $string, 3);
    }


    /**
     * retrieves from the session the last randomly generated path of the attached files for the current mail
     * or generate a new one
     *
     * @param string|null $root
     * @param bool $forceMkDir
     * @param int $randomBytesLength
     * @param int $strSplitLength
     * @return string
     * @throws Exception
     */
    public static function getAttachmentsPath(
        string $root = null,
        bool   $forceMkDir = false,
        int    $randomBytesLength = 6,
        int    $strSplitLength = 2
    ): string
    {


        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);

        if (isset($session->currentAttachmentsPath)) {
            return $session->currentAttachmentsPath;
        }


        if (empty($root)) {
            $root = Episciences_Mail_Send::FROM_MAILING;
        }

        $folders = str_split(bin2hex(random_bytes($randomBytesLength)), $strSplitLength);

        if (!is_array($folders)) {
            $folders = [];
        }

        $path = REVIEW_FILES_PATH;

        $path .= Episciences_Mail_Send::ATTACHMENTS;
        $path .= DIRECTORY_SEPARATOR;
        $path .= $root;
        $path .= DIRECTORY_SEPARATOR;

        foreach ($folders as $val) {
            $path .= $val . DIRECTORY_SEPARATOR;

        }

        if ($forceMkDir) {
            self::recursiveMkdir($path);
        }

        return $path;

    }

    /**
     * Resolve an attachment name inside the attachments directory.
     *
     * Only a flat file name is accepted. The resolved file must be a regular file
     * located under $baseDir (symbolic links pointing outside are rejected).
     * The returned path is built from $baseDir (not from realpath()) so that it keeps
     * the same prefix as the other attachment paths of the application.
     *
     * @param string $baseDir attachments directory
     * @param mixed $name name submitted by the client
     * @return string|null full path, or null if the name is not acceptable
     */
    public static function resolveAttachmentPath(string $baseDir, mixed $name): ?string
    {
        if (!is_string($name) || $name === '' || $name === '.' || $name === '..'
            || $name !== basename($name) || str_contains($name, "\0") || str_contains($name, '\\')) {
            return null;
        }

        $baseDir = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR;
        $realBase = realpath($baseDir);
        $realFile = realpath($baseDir . $name);

        if ($realBase === false || $realFile === false || !is_file($realFile)) {
            return null;
        }

        if (!str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $baseDir . $name;
    }

    /**
     * Keep only the attachment names that resolve inside the attachments directory
     * (see resolveAttachmentPath()). The list is re-indexed.
     *
     * @param string $baseDir attachments directory
     * @param array<mixed> $names names submitted by the client
     * @return array<string> accepted names
     */
    public static function filterAttachmentNames(string $baseDir, array $names): array
    {
        return array_values(array_filter($names, static fn($name) => self::resolveAttachmentPath($baseDir, $name) !== null));
    }

    /**
     * Return the attachment names that do not resolve inside the attachments directory
     * (see resolveAttachmentPath()), e.g. an empty name or a file whose upload failed.
     *
     * @param string $baseDir attachments directory
     * @param array<mixed> $names names submitted by the client
     * @return array<mixed> rejected names
     */
    public static function rejectedAttachmentNames(string $baseDir, array $names): array
    {
        return array_values(array_filter($names, static fn($name) => self::resolveAttachmentPath($baseDir, $name) === null));
    }

    public static function startsWithNumber(string $string): bool
    {
        return $string !== '' && ctype_digit($string[0]);
    }

    /**
     * @param string $path
     * @param int $permissions
     * @return string
     */
    public static function recursiveMkdir(string $path, int $permissions = self::DEFAULT_MKDIR_PERMISSIONS): string
    {

        if (!is_dir($path) && !mkdir($path, $permissions, true) && !is_dir($path)) {
            throw new \RuntimeException(sprintf('Directory "%s" was not created', $path));
        }

        return $path;

    }


    /**
     * @param string $markdown
     * @param array $options
     * @param string $converterType
     * @return \League\CommonMark\Output\RenderedContentInterface|string
     */
    public static function convertMarkdownToHtml(
        string $markdown,
        array  $options = [],
        string $converterType = 'commonMark'
    )
    {

        $options = empty($options) ? [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ] : $options;


        if ($converterType === 'commonMark') {

            $converter = new CommonMarkConverter($options);

        } elseif ($converterType === 'gitHub') {

            $converter = new GithubFlavoredMarkdownConverter($options);

        } else {
            $message = "Invalid Converter type: available converters: 'commonMark' and 'gitHub'";
            throw new InvalidArgumentException($message);
        }

        try {
            return $converter->convert($markdown);
        } catch (\League\CommonMark\Exception\CommonMarkException $e) {
            trigger_error($e->getMessage());
            return $markdown;
        }
    }


    /**
     * @param string $html
     * @param array $options : the options to be enabled
     * @return string
     */
    public static function convertHtmlToMarkdown(string $html, array $options = []): string
    {

        $converter = new HtmlConverter();
        $config = $converter->getConfig();

        if (empty($options)) {

            //By default, HTML To Markdown preserves HTML tags without Markdown equivalents, like <span> and <div>.
            //To strip HTML tags that don't have a Markdown equivalent while preserving the content inside them

            $config->setOption('strip_tags', true);

        } else {
            foreach ($options as $key) {
                $config->setOption($key, true);
            }
        }

        return $converter->convert($html);


    }


    public static function isDoi(string $doi = ''): bool
    {
        return !($doi === '' || !preg_match("/^10.\d{4,9}\/[-._;()\/:A-Z0-9]+$/i", $doi));
    }

    /**
     * Validate DOI format and length with proper error handling
     *
     * @param string $doi The DOI to validate
     * @param int $maxLength Maximum allowed length (default 200)
     * @return string The validated and trimmed DOI
     * @throws InvalidArgumentException If DOI is invalid or too long
     */
    public static function validateDoi(string $doi, int $maxLength = 200): string
    {
        $doi = trim($doi);

        if (empty($doi)) {
            throw new InvalidArgumentException('DOI cannot be empty');
        }

        if (!self::isDoi($doi)) {
            throw new InvalidArgumentException('Invalid DOI format: ' . $doi);
        }

        if (strlen($doi) > $maxLength) {
            throw new InvalidArgumentException("DOI exceeds maximum length of {$maxLength} characters");
        }

        return $doi;
    }

    /**
     * @param string $strDoi
     * @return bool
     */
    public static function isDoiWithUrl(string $strDoi): bool
    {
        $pattern = '~^((https?://)?(dx\.)?doi\.org/)?10.\d{4,9}/[-._;()\/:A-Z0-9]+$~i';
        return (bool)preg_match($pattern, $strDoi);
    }

    /**
     * Validate ORCID identifier format
     *
     * ORCID format: 0000-0002-1825-0097
     * Four groups of four digits separated by hyphens
     * Last digit can be 0-9 or X (checksum)
     *
     * @param string $orcid The ORCID identifier to validate
     * @return bool True if valid ORCID format, false otherwise
     */
    public static function isValidOrcid(string $orcid): bool
    {
        $orcid = trim($orcid);

        if (empty($orcid)) {
            return false;
        }

        // ORCID format: 4 groups of 4 digits separated by hyphens, last digit can be X
        return (bool)preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[0-9X]$/', $orcid);
    }

    /**
     * @param string $halId
     * @return bool
     */
    public static function isHal(string $halId): bool
    {
        return (bool)preg_match("/^[a-z]+[_-][0-9]{8}(v[0-9]*)?$/", $halId);
    }

    /**
     * @param string $halId
     * @return array
     */
    public static function getHalIdAndVer(string $halId): array
    {
        $matches = [];
        preg_match("/([a-z]+[_-][0-9]{8})(v[0-9]*)?/", $halId, $matches);
        return $matches;
    }

    /**
     * @param string $url
     * @return array
     */
    public static function getHalIdInString(string $url): array
    {

        $matches = [];
        preg_match("~[a-z]+[_-][0-9]{8}(v[0-9]*)?~", $url, $matches);
        return $matches;
    }

    /**
     * Splits the HAL id found in a value (bare id or URL) from its version suffix.
     *
     * @return array{0: string, 1: string, 2: int}|null [HAL id as found, HAL id
     *         without its version suffix, version (0 when none)], or null when
     *         the value carries no HAL id
     */
    public static function splitHalIdentifier(string $value): ?array
    {
        $halMatch = self::getHalIdInString($value);

        if (empty($halMatch)) {
            return null;
        }

        $halId = $halMatch[0];
        $versionSuffix = $halMatch[1] ?? '';

        if ($versionSuffix === '') {
            return [$halId, $halId, 0];
        }

        return [$halId, substr($halId, 0, -strlen($versionSuffix)), (int)ltrim($versionSuffix, 'v')];
    }

    /**
     * Whether a value can safely become an href: an absolute http(s) URL
     * (scheme in any case) with no quote, angle bracket or whitespace. Also
     * called from the paper stylesheets through php:function.
     */
    public static function isHttpUrl(string $url): bool
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && preg_match('/["\'<>\s]/', $url) !== 1;
    }

    /**
     * Check if a string is a HAL URL containing a valid HAL identifier
     * @param string $url
     * @return bool
     */
    public static function isHalUrl(string $url): bool
    {
        // Check if it's a URL that contains a HAL identifier
        if (preg_match('~^https?://[^/]*hal[^/]*/~', $url)) {
            $matches = self::getHalIdInString($url);
            return !empty($matches) && self::isHal($matches[0]);
        }
        return false;
    }

    /**
     * @param string $swhid
     * @return bool
     */
    public static function isSoftwareHeritageId(string $swhid): bool
    {
        return (bool)preg_match("/^swh:1:(cnt|dir|rel|rev|snp):[0-9a-f]{40}(;(origin|visit|anchor|path|lines)=\S+)*$/", $swhid);
    }

    /**
     * @param string $swhid
     * @return array
     */
    public static function getSoftwareHeritageDirId(string $swhid): array
    {
        $matches = [];
        preg_match("/swh:1:dir:[0-9a-f]{40}(;(origin|visit|anchor|path|lines)=\S+)*$/", $swhid, $matches);
        return $matches;
    }


    /**
     * Extracts a raw Handle string from a full Handle URL, excluding DOIs.
     *
     * @param string $input Input string
     * @return string Cleaned handle (original string if not a Handle URL or if it’s a DOI)
     */
    public static function cleanHandle(string $input): string
    {
        $input = trim($input);

        // Skip cleaning if it’s a DOI URL
        if (preg_match('~^https?://doi\.org/~i', $input)) {
            return $input;
        }

        // Clean Handle.net URLs (with or without protocol)
        return preg_replace(
            '~^(https?:\/\/)?hdl\.handle\.net\/~i',
            '',
            $input
        );
    }

    /**
     * Validates whether a string is a Handle (Handle.net) identifier.
     * DOIs (starting with "10.") are explicitly excluded.
     *
     * @param string $handle The handle to validate
     * @param bool $clean Whether to clean the handle first (removing URL prefixes)
     * @return bool True if valid handle, false otherwise
     */
    public static function isHandle(string $handle, bool $clean = true): bool
    {
        if ($clean) {
            $handle = self::cleanHandle($handle);
        }

        // Exclude DOIs (common DOI prefix pattern)
        if (preg_match('/^10\.\d{4,9}\//', $handle)) {
            return false;
        }

        // Basic Handle regex
        $pattern = '/^[0-9]+(\.[0-9]+)*\/[^\s]+$/u';
        return (bool)preg_match($pattern, $handle);
    }

    /**
     * @param string $arxiv
     * @return bool
     */
    public static function isArxiv(string $arxiv): bool
    {
        return (bool)preg_match("/^(([0-9]{4}\.[0-9]{4,5})|([a-zA-Z\.-]+\/[0-9]{7}))$/", $arxiv);
    }

    public static function checkIsArxivUrl(string $url)
    {
        $matches = [];
        preg_match("/^https?:\/\/arxiv\.org\/abs\/((?:\d{4}.\d{4,5}|[a-z\-]+(?:\.[A-Z]{2})?\/\d{7})(?:v\d+)?)/"
            , $url, $matches);
        return $matches;
    }


    /**
     * @param string $doi
     * @return array
     */
    public static function checkIsDoiFromArxiv(string $doi)
    {
        $matches = [];
        preg_match("~/arxiv\.~i", $doi, $matches);
        return $matches;
    }


    public static function checkValueType($value): bool|string
    {
        if (empty($value) || !is_string($value)) {
            return false;
        }

        $checks = [
            'hal' => fn($val) => self::isHalUrl($val) || self::isHal($val),
            'doi' => fn($val) => self::isDoi($val),
            'software' => fn($val) => self::isSoftwareHeritageId($val),
            'arxiv' => fn($val) => self::isArxiv($val),
            'handle' => fn($val) => self::isHandle($val),
            'url' => fn($val) => Zend_Uri::check($val)
        ];

        foreach ($checks as $type => $checkFunction) {
            if ($checkFunction($value)) {
                return $type;
            }
        }

        return false;
    }

    public static function getCleanedUuid(string $uuid = null): string
    {
        if (!self::isUuid($uuid)) {
            return '';
        }

        return str_replace('-', '', $uuid);
    }


    public static function isUuid(string $uuid = null): bool
    {

        if (empty(trim((string)$uuid))) {
            return false;
        }

        return \Ramsey\Uuid\Uuid::isValid($uuid);

    }

    public static function reduceXmlSize(string $xml): string
    {
        $dom = new DOMDocument();

        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = false;
        $dom->loadXML($xml);
        return $dom->saveXML();
    }

    /**
     * Trim the regex pattern to remove delimiters.
     * @param string $pattern
     * @param string $delimiter
     * @return string
     */
    public static function trimPattern(string $pattern, string $delimiter = '#'): string
    {
        return str_replace([sprintf('%s^', $delimiter), $delimiter], '', $pattern);
    }


    /**
     * Process translations and remove keys based on conditions.
     * @param array $translations
     * @param string $lang
     * @param string $file
     * @param string $pattern
     * @return void
     */
    private static function processTranslations(array &$translations, string $lang, string $file, string &$pattern): void
    {
        foreach ($translations as $key => $translation) {
            if ($file === Episciences_Mail_TemplatesManager::TPL_TRANSLATION_FILE_NAME) { // @see RT#228342: to avoid renaming the keys in the database and on the server
                self::handleTemplateFile($translations, $key, $lang, $pattern);
            } elseif (preg_match($pattern, $key)) {
                unset($translations[$key]);
            }
        }
    }

    /**
     * @param array $translations
     * @param string $key
     * @param string $lang
     * @param string $pattern
     * @return void
     */
    private static function handleTemplateFile(array &$translations, string $key, string $lang, string &$pattern): void
    {

        $cleanedPattern = self::trimPattern($pattern);
        $cleanedKey = Episciences_Mail_TemplatesManager::cleanKey($key);

        if ($cleanedKey === $cleanedPattern) {
            unset($translations[$key]);
        }
    }


    /**
     * Convert between ISO 639-2/T and ISO 639-2/B codes.
     *
     * @param string $code ISO 639-2 code (either /T or /B).
     * @return string Converted code (or the same code if no mapping exists or invalid input).
     */
    public static function convertIso639Code(string $code): string
    {
        if (empty($code) || strlen($code) !== 3) {
            return $code;
        }

        $code = strtolower($code);

        return self::ISO639_BIDIRECTIONAL_MAP[$code] ?? $code;
    }

    /**
     * Clean whitespace and control characters from strings or arrays (PHP 8.1+ compatible)
     *
     * This method normalizes whitespace in strings or recursively processes arrays.
     * It removes excessive spaces, tabs, newlines, and optionally BR tags and UTF-8 special characters.
     *
     * @param string|array|null $input The input to clean (string, array, or null)
     * @param bool $stripBr Whether to convert BR tags to spaces before processing (default: true)
     * @param bool $allUtf8 Whether to remove all UTF-8 special whitespace characters (default: false)
     * @return string|array Empty string for null string input, empty array for null/empty array input,
     *                     cleaned string otherwise, or array with cleaned values
     *
     * @example
     * // String cleaning
     * spaceCleaner("  hello   world  ") // Returns: "hello world"
     * spaceCleaner(null) // Returns: ""
     * spaceCleaner("hello<br>world") // Returns: "hello world"
     * spaceCleaner("hello<br>world", false) // Returns: "hello<br>world"
     *
     * // Array cleaning
     * spaceCleaner(["  test  ", null, "  value  "]) // Returns: ["test", "", "value"]
     * spaceCleaner(null, true, false) // Returns: ""
     */
    public static function spaceCleaner(
        string|array|null $input,
        bool              $stripBr = true,
        bool              $allUtf8 = false
    ): string|array
    {
        // Handle null input
        if ($input === null) {
            return '';
        }

        // Handle array input recursively
        if (is_array($input)) {
            $result = [];
            foreach ($input as $value) {
                $cleaned = self::spaceCleaner($value, $stripBr, $allUtf8);
                if ($cleaned !== null) {
                    $result[] = $cleaned;
                }
            }
            return array_filter($result, static fn($val) => $val !== null);
        }

        // Handle empty strings
        if ($input === '') {
            return '';
        }

        // Strip BR tags if requested
        if ($stripBr) {
            $input = preg_replace("/<br[[:space:]]*\/?[[:space:]]*>/i", " ", $input);
        }

        // Normalize regular whitespace (spaces, tabs, newlines, carriage returns)
        // Keep non-breaking spaces and other UTF-8 spaces intact unless $allUtf8 is true
        $input = preg_replace('/[\n\t\r ]+/', ' ', $input);

        // Remove control characters (ASCII 1-31, excluding those already handled)
        $input = preg_replace("/[\x1-\x1f]/", "", $input);

        // Optionally remove all UTF-8 special whitespace characters
        if ($allUtf8) {
            // Remove various UTF-8 whitespace and control characters
            // \x7F-\xA0: DEL and non-breaking space range
            // \xAD: soft hyphen
            // \x{2009}: thin space
            $input = preg_replace('/[\x7F-\xA0\xAD\x{2009}]/u', '', $input);
        }

        // Remove duplicate spaces that may have been created
        $input = preg_replace('/\s\s+/u', ' ', $input);

        return trim($input);
    }


    public static function isIPv6(?string $ipv6): bool
    {
        return $ipv6 !== null && filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    /**
     * To decode only &amp; to & (without affecting other HTML entities)
     * @param string|array $string
     * @return string|array
     */

    public static function decodeAmpersand(string|array $string): string|array
    {
        return str_replace('&amp;', '&', $string);
    }

    public static function parseGuidFromText(string $string): ?string
    {
        $pattern = '/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/';

        if (preg_match($pattern, $string, $matches)) {
            return $matches[0];
        }

        return null;
    }


    /**
     * @throws FileGetContentsException
     */
    public static function safeFileGetContents(string $url, $timeout = 5): string
    {
        set_error_handler(static function ($code, $message) use ($url) {
            throw new FileGetContentsException($url, $message, $code);
        });

        $options = [
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout, // timeout en secondes
                // The header must live under 'http' and be a header line string,
                // otherwise the User-Agent was never sent.
                'header' => 'User-Agent: ' . EPISCIENCES_USER_AGENT
            ]
        ];

        $context = stream_context_create($options);
        try {
            $content = file_get_contents($url, false, $context);
        } finally {
            restore_error_handler();
        }
        return $content;
    }


    /**
     * Subtract a time interval from a given date.
     *
     * @param string|DateTime $date The start date (string or DateTime object)
     * @param string $interval The interval in text format (e.g., “1 day”, “2 months”)
     * @return DateTime The modified DateTime object
     * @throws Exception If the date or time range is invalid
     */
    private static function subDateIntervalDateTime(string|DateTime $date, string $interval): DateTime
    {

        if ($date instanceof DateTime) {
            $result = clone $date; // We clone so as not to alter the original
        } else {
            try {
                $result = new DateTime($date);

            } catch (\Exception $e) {
                throw new \InvalidArgumentException("Invalid date format: '{$date}'", 0, $e);
            }

        }

        $warning = null;
        set_error_handler(static function(int $errno, string $errstr) use (&$warning): bool {
            $warning = $errstr;
            return true;
        });

        try {
            // PHP 8.3 replaced the "return false and raise a warning" behaviour with a thrown
            // DateMalformedIntervalStringException. Both shapes are normalised into the
            // InvalidArgumentException this method is documented to raise, so callers do not have
            // to care which PHP version they run on.
            $dateInterval = DateInterval::createFromDateString($interval);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException("Invalid interval format: {$interval}", 0, $e);
        } finally {
            // In a finally block: on PHP 8.3 the call above throws, and the handler would
            // otherwise stay installed and swallow warnings for the rest of the process.
            restore_error_handler();
        }

        if ($dateInterval === false || $warning !== null) {
            throw new \InvalidArgumentException("Invalid interval format: {$interval}");
        }

        $result->sub($dateInterval);

        return $result;
    }

    /**
     * @param string $date
     * @param string $interval
     * @param string $format
     * @return string
     * @throws Exception
     */

    public static function subDateInterval(string $date, string $interval, string $format = 'Y-m-d'): string
    {
        return self::subDateIntervalDateTime($date, $interval)->format($format);
    }
}
