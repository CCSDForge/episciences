<?php

use Episciences\AppRegistry;
use Episciences\Security\AccessLog;

/**
 * Classe permettant d'écrire des fichiers de langues (format php)
 * @author yannick
 *
 */
class Ccsd_Lang_Writer
{
	/**
	 * Tableau des traductions
	 * @var array
	 */
	protected $_data = array();
		
	/**
	 * Langues
	 * @var array
	 */
	protected $_languages = array();
		
	/**
	 * Répertoire de stockage des fichiers de traduction
	 * @var string
	 */
	protected $_dirPath = '';
	
	public function __construct($data)
	{
		if (!is_array($data)) {
			return;
		}

		foreach ($data as $key => $row) {
			if (!is_array($row)) {
				continue;
			}
			foreach ($row as $lang => $value) {
				if (!in_array($lang, $this->_languages, true)) {
					$this->_languages[] = $lang;
				}
				if (is_scalar($value) || $value === null) {
					$this->_data[$lang][$key] = (string)$value;
				}
			}
		}
	}
	
	/**
	 * Ecriture des fichiers de traduction
	 * @param string $dirPath Répertoire de stockage des fichiers de langues
	 * @param string $prefixFilename Nom du fichier de langue
	 * @return bool
	 */
	public function write($dirPath = '', $prefixFilename = '')
	{
		if ($dirPath == '') {
			foreach ($this->_languages as $lang) {
				Zend_Debug::dump($this->createFileContent($this->_data[$lang] ?? []));
			}
			return true;
		}

		$baseDir = $this->prepareTargetFolders((string)$dirPath, (string)$prefixFilename);
		if ($baseDir === null) {
			return false;
		}

		foreach ($this->_languages as $lang) {
			$this->writeFile($baseDir . $lang . '/', $prefixFilename . '.php', $lang);
		}

		return true;
	}
	
	protected function writeFile ($dir, $filename, $lang)
	{
		if (! is_dir($dir)) {
			mkdir($dir, 0777, true);
		}
		$fullPath = $dir . $filename;
		file_put_contents($fullPath, $this->createFileContent($this->_data[$lang] ?? []));

		// Invalidate OPcache if enabled to ensure immediate reload in the next request
		if (function_exists('opcache_invalidate')) {
			opcache_invalidate($fullPath, true);
		}
		// Clear file status cache
		clearstatcache(true, $fullPath);
	}
	
	
	/**
	 * Ajout de traductions à la suite dans le fichier
	 * @param string $dirPath Répertoire de stockage des fichiers de langues
	 * @param string $prefixFilename Nom du fichier de langue
	 * @return bool
	 */
	public function add($dirPath = '', $prefixFilename = '')
	{
		$baseDir = $this->prepareTargetFolders((string)$dirPath, (string)$prefixFilename);
		if ($baseDir === null) {
			return false;
		}

		foreach ($this->_languages as $lang) {
			$filePath = $baseDir . $lang . '/' . $prefixFilename . '.php';
			if (is_file($filePath)) {
				//Le fichier existe on le modifie
				$this->_data[$lang] = array_merge($this->readFile($filePath), $this->_data[$lang] ?? []);
			}
			$this->writeFile($baseDir . $lang . '/', $prefixFilename . '.php', $lang);
		}

		return true;
	}
	
	protected function readFile ($file)
	{
		if (!is_file($file)) {
			return array();
		}

		$array = include $file;
		return is_array($array) ? $array : array();
	}
	
	/**
	 * Création du fichier de langue
	 * @param array $data
	 * @return string
	 */
	protected function createFileContent($data)
	{
		return '<?php' . PHP_EOL . 'return ' . var_export($data, true) . ';' . PHP_EOL;
	}

	private function prepareTargetFolders(string $dirPath, string $prefixFilename): ?string
	{
		if (!self::isSingleFileName($prefixFilename)) {
			AccessLog::denied(AccessLog::UNSAFE_PATH, 'translation_file_name');
			return null;
		}

		foreach ($this->_languages as $lang) {
			if (!self::isValidLanguageCode($lang)) {
				AccessLog::denied(AccessLog::UNSAFE_PATH, 'translation_language_format');
				return null;
			}
		}

		// The languages folder of a journal may not exist yet: create it, as before.
		if ($dirPath === '' || (!is_dir($dirPath) && !mkdir($dirPath, 0777, true) && !is_dir($dirPath))) {
			AppRegistry::getMonoLogger()?->warning('Translation folder could not be created', ['folder' => $dirPath]);
			return null;
		}

		$baseDir = rtrim($dirPath, '/') . '/';
		foreach ($this->_languages as $lang) {
			$langDir = $baseDir . $lang;
			if (!is_dir($langDir) && !mkdir($langDir, 0777, true) && !is_dir($langDir)) {
				AppRegistry::getMonoLogger()?->warning('Translation folder could not be created', ['folder' => $langDir]);
				return null;
			}
			if (!self::isFolderUnder($langDir, $baseDir)) {
				AccessLog::denied(AccessLog::UNSAFE_PATH, 'outside_base_directory');
				return null;
			}
		}

		return $baseDir;
	}

	private static function isSingleFileName(mixed $file): bool
	{
		return is_string($file)
			&& $file !== ''
			&& $file !== '.'
			&& $file !== '..'
			&& strpbrk($file, "/\\\0") === false;
	}

	private static function isValidLanguageCode(mixed $lang): bool
	{
		return is_string($lang) && preg_match('/^[a-z]{2,3}(_[A-Z]{2})?\z/', $lang) === 1;
	}

	private static function isFolderUnder(string $folder, string $base): bool
	{
		$resolvedFolder = realpath($folder);
		$resolvedBase = realpath($base);

		return $resolvedFolder !== false
			&& $resolvedBase !== false
			&& str_starts_with($resolvedFolder, rtrim($resolvedBase, '/') . '/');
	}
	
}