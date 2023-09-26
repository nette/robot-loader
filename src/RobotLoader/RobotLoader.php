<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Loaders;

use function extension_loaded, function_exists, is_array, is_string, ord, sprintf, strlen;
use const PHP_OS_FAMILY;


/**
 * Scans directories for PHP classes, interfaces, traits, and enums and autoloads them on demand.
 * Unlike PSR-4, does not require any naming conventions — classes are discovered by content.
 *
 * <code>
 * $loader = new Nette\Loaders\RobotLoader;
 * $loader->addDirectory('app');
 * $loader->excludeDirectory('app/exclude');
 * $loader->setCacheDirectory('temp');
 * $loader->register();
 * </code>
 */
class RobotLoader
{
	private const RetryLimit = 3;

	/** @var list<string> */
	public array $ignoreDirs = ['.*', '*.old', '*.bak', '*.tmp', 'temp'];

	/** @var list<string> */
	public array $acceptFiles = ['*.php'];
	private bool $autoRebuild = true;
	private bool $reportParseErrors = true;

	/** @var list<string> */
	private array $scanPaths = [];

	/** @var list<string> */
	private array $excludeDirs = [];

	/** @var array<class-string, array{string, int}>  class => [file, time] */
	private array $classes = [];
	private bool $cacheLoaded = false;
	private bool $refreshed = false;

	/** @var array<string, int>  class => counter */
	private array $missingClasses = [];

	/** @var array<string, int>  file => mtime */
	private array $emptyFiles = [];
	private ?string $cacheDirectory = null;
	private bool $needSave = false;


	public function __construct()
	{
		if (!extension_loaded('tokenizer')) {
			throw new \LogicException('PHP extension Tokenizer is not loaded.');
		}
	}


	/**
	 * Saves the cache if it was modified during the request.
	 */
	public function __destruct()
	{
		if ($this->needSave) {
			$this->saveCache();
		}
	}


	/**
	 * Registers the autoloader via spl_autoload_register().
	 * @param  bool  $prepend  Prepend instead of append to the autoloader stack.
	 */
	public function register(bool $prepend = false): static
	{
		spl_autoload_register($this->tryLoad(...), prepend: $prepend);
		return $this;
	}


	/**
	 * Autoloads the requested class, interface, trait, or enum.
	 */
	public function tryLoad(string $type): void
	{
		$this->loadCache();

		$missing = $this->missingClasses[$type] ?? null;
		if ($missing >= self::RetryLimit) {
			return;
		}

		[$file, $mtime] = $this->classes[$type] ?? [null, null];

		if ($this->autoRebuild) {
			if (!$this->refreshed) {
				if (!$file || !is_file($file)) {
					$this->refreshClasses();
					[$file] = $this->classes[$type] ?? [null, null];
					$this->needSave = true;

				} elseif (filemtime($file) !== $mtime) {
					$this->updateFile($file);
					[$file] = $this->classes[$type] ?? [null, null];
					$this->needSave = true;
				}
			}

			if (!$file || !is_file($file)) {
				$this->missingClasses[$type] = ++$missing;
				$this->needSave = true;
				unset($this->classes[$type]);
				$file = null;
			}
		}

		if ($file) {
			(static function ($file) { require $file; })($file);
		}
	}


	/**
	 * Adds one or more directories (or individual files) to scan for classes.
	 */
	public function addDirectory(string ...$paths): static
	{
		$this->scanPaths = [...$this->scanPaths, ...array_values($paths)];
		return $this;
	}


	/**
	 * Controls whether PHP parse errors in scanned files are rethrown. Enabled by default.
	 */
	public function reportParseErrors(bool $state = true): static
	{
		$this->reportParseErrors = $state;
		return $this;
	}


	/**
	 * Excludes one or more directories (or individual files) from scanning.
	 */
	public function excludeDirectory(string ...$paths): static
	{
		$this->excludeDirs = [...$this->excludeDirs, ...array_values($paths)];
		return $this;
	}


	/**
	 * Returns all indexed classes with their file paths.
	 * @return array<class-string, string>  class => filename
	 */
	public function getIndexedClasses(): array
	{
		$this->loadCache();
		$res = [];
		foreach ($this->classes as $class => [$file]) {
			$res[$class] = $file;
		}

		return $res;
	}


	/**
	 * Rebuilds the class index from scratch, discarding any previously cached data.
	 */
	public function rebuild(): void
	{
		$this->cacheLoaded = true;
		$this->classes = $this->missingClasses = $this->emptyFiles = [];
		$this->refreshClasses();
		if ($this->cacheDirectory) {
			$this->saveCache();
		}
	}


	/**
	 * Loads the cached index and incrementally updates it for any changed files.
	 */
	public function refresh(): void
	{
		$this->loadCache();
		if (!$this->refreshed) {
			$this->refreshClasses();
			$this->saveCache();
		}
	}


	/**
	 * Scans all configured paths and updates the class index, reusing cached mtimes to skip unchanged files.
	 */
	private function refreshClasses(): void
	{
		$this->refreshed = true; // prevents calling refreshClasses() or updateFile() in tryLoad()
		$files = $this->emptyFiles;
		$classes = [];
		foreach ($this->classes as $class => [$file, $mtime]) {
			$files[$file] = $mtime;
			$classes[$file][] = $class;
		}

		$this->classes = $this->emptyFiles = [];

		foreach ($this->scanPaths as $path) {
			$iterator = is_file($path)
				? [$path]
				: $this->createFileIterator($path);

			foreach ($iterator as $file) {
				$mtime = (int) filemtime($file);
				$foundClasses = isset($files[$file]) && $files[$file] === $mtime
					? ($classes[$file] ?? [])
					: $this->scanPhp($file);

				if (!$foundClasses) {
					$this->emptyFiles[$file] = $mtime;
				}

				$files[$file] = $mtime;
				$classes[$file] = []; // prevents the error when adding the same file twice

				foreach ($foundClasses as $class) {
					if (isset($this->classes[$class])) {
						throw new \RuntimeException(sprintf(
							'Ambiguous class %s resolution; defined in %s and in %s.',
							$class,
							$this->classes[$class][0],
							$file,
						));
					}

					$this->classes[$class] = [$file, $mtime];
					unset($this->missingClasses[$class]);
				}
			}
		}
	}


	/**
	 * Creates a recursive file iterator for the given directory, applying ignore and exclude filters.
	 * @throws \RuntimeException  If the directory does not exist.
	 */
	private function createFileIterator(string $dir): \Generator
	{
		if (!is_dir($dir)) {
			throw new \RuntimeException(sprintf("Directory '%s' not found.", $dir));
		}

		$dir = realpath($dir) ?: $dir; // realpath does not work in phar
		$disallow = [];
		foreach ([...$this->ignoreDirs, ...$this->excludeDirs] as $item) {
			if ($item = realpath($item)) {
				$disallow[$item] = true;
			}
		}

		yield from $this->traverseDir($dir, $disallow);
	}


	/** @param  array<string, true>  $disallow */
	private function traverseDir(string $dir, array $disallow): \Generator
	{
		try {
			$files = new \FilesystemIterator(
				$dir,
				\FilesystemIterator::FOLLOW_SYMLINKS
				| \FilesystemIterator::SKIP_DOTS
				| \FilesystemIterator::CURRENT_AS_PATHNAME
				| \FilesystemIterator::UNIX_PATHS,
			);
		} catch (\RuntimeException) {
			return;
		}

		foreach ($files as $file) {
			assert(is_string($file));
			$realPath = realpath($file);
			$file = $realPath ?: $file;
			if ($realPath && isset($disallow[$realPath])) {
				continue;
			} elseif (is_dir($file) && !self::matches(basename($file), $this->ignoreDirs)) {
				yield from $this->traverseDir($file, $disallow);
			} elseif (is_file($file) && self::matches(basename($file), $this->acceptFiles)) {
				yield $file;
			}
		}
	}


	/** @param  list<string>  $masks */
	private static function matches(string $file, array $masks): bool
	{
		foreach ($masks as $mask) {
			if (fnmatch($mask, $file)) {
				return true;
			}
		}
		return false;
	}


	/**
	 * Re-scans a single file and updates the class index accordingly.
	 */
	private function updateFile(string $file): void
	{
		foreach ($this->classes as $class => [$prevFile]) {
			if ($file === $prevFile) {
				unset($this->classes[$class]);
			}
		}

		$foundClasses = is_file($file) ? $this->scanPhp($file) : [];

		foreach ($foundClasses as $class) {
			[$prevFile, $prevMtime] = $this->classes[$class] ?? [null, null];

			if (isset($prevFile) && @filemtime($prevFile) !== $prevMtime) { // @ file may not exist
				$this->updateFile($prevFile);
				[$prevFile] = $this->classes[$class] ?? [null, null];
			}

			if (isset($prevFile)) {
				throw new \RuntimeException(sprintf(
					'Ambiguous class %s resolution; defined in %s and in %s.',
					$class,
					$prevFile,
					$file,
				));
			}

			$this->classes[$class] = [$file, (int) filemtime($file)];
		}
	}


	/**
	 * Extracts class, interface, trait, and enum names from a PHP file using token parsing.
	 * @return list<class-string>
	 */
	private function scanPhp(string $file): array
	{
		$code = file_get_contents($file);
		$expected = false;
		$namespace = $name = '';
		$level = $minLevel = 0;
		$classes = [];

		try {
			$tokens = \PhpToken::tokenize($code, TOKEN_PARSE);
		} catch (\CompileError $e) {
			if ($this->reportParseErrors) {
				$rp = new \ReflectionProperty($e, 'file');
				$rp->setValue($e, $file);
				throw $e;
			}

			$tokens = [];
		}

		foreach ($tokens as $pos => $token) {
			switch ($token->id) {
				case T_COMMENT:
				case T_DOC_COMMENT:
				case T_WHITESPACE:
					continue 2;

				case T_STRING:
				case T_NAME_QUALIFIED:
					if ($expected) {
						$name .= $token->text;
					}

					continue 2;

				case T_NAMESPACE:
				case T_CLASS:
				case T_INTERFACE:
				case T_TRAIT:
				case T_ENUM:
					$expected = $token->id;
					$name = '';
					continue 2;
			}

			if ($expected) {
				if ($expected === T_NAMESPACE) {
					$namespace = $name ? $name . '\\' : '';
					$minLevel = $token->text === '{' ? 1 : 0;

				} elseif ($name && $level === $minLevel) {
					$classes[] = $namespace . $name;
				}

				$expected = null;
			}

			switch ($token->id) {
				case T_CURLY_OPEN:
				case T_DOLLAR_OPEN_CURLY_BRACES:
				case ord('{'):
					$level++;
					break;

				case T_IF:
				case T_FOR:
				case T_FOREACH:
				case T_WHILE:
				case T_SWITCH:
				case T_DECLARE:
					$level += self::hasAlternativeSyntax($tokens, $pos) ? 1 : 0;
					break;

				case ord('}'):
				case T_ENDIF:
				case T_ENDFOR:
				case T_ENDFOREACH:
				case T_ENDWHILE:
				case T_ENDSWITCH:
				case T_ENDDECLARE:
					$level--;
			}
		}

		return $classes;
	}


	/**
	 * Is the header of the control structure at the given position followed by a colon?
	 * @param  \PhpToken[]  $tokens
	 */
	private static function hasAlternativeSyntax(array $tokens, int $pos): bool
	{
		$depth = 0;
		do {
			$token = $tokens[++$pos];
			$depth += match ($token->id) {
				ord('(') => 1,
				ord(')') => -1,
				default => 0,
			};
		} while ($depth || $token->isIgnorable());

		do {
			$token = $tokens[++$pos];
		} while ($token->isIgnorable());

		return $token->id === ord(':');
	}


	/********************* caching ****************d*g**/


	/**
	 * Enables or disables automatic cache refresh on every autoload attempt. Enabled by default.
	 * Disable in production for better performance; clear the cache manually on deployment.
	 */
	public function setAutoRefresh(bool $state = true): static
	{
		$this->autoRebuild = $state;
		return $this;
	}


	/**
	 * Sets the directory for storing the class index cache. Must be an absolute path.
	 */
	public function setCacheDirectory(string $dir): static
	{
		if (!is_dir($dir) && !@mkdir($dir, recursive: true) && !is_dir($dir)) { // @ - dir may already exist
			throw new \RuntimeException("Unable to create directory '$dir'");
		}
		$this->cacheDirectory = $dir;
		return $this;
	}


	/** @deprecated  use setCacheDirectory() */
	public function setTempDirectory(string $dir): static
	{
		return $this->setCacheDirectory($dir);
	}


	/**
	 * Loads the class index from the cache file, building it from scratch if it does not exist yet.
	 */
	private function loadCache(): void
	{
		if ($this->cacheLoaded) {
			return;
		}

		$this->cacheLoaded = true;

		$file = $this->generateCacheFileName();

		// Solving atomicity to work everywhere is really pain in the ass.
		// 1) We want to do as little as possible IO calls on production and also directory and file can be not writable (#19)
		// so on Linux we include the file directly without shared lock, therefore, the file must be created atomically by renaming.
		// 2) On Windows file cannot be renamed-to while is open (ie by include() #11), so we have to acquire a lock.
		$lock = PHP_OS_FAMILY === 'Windows'
			? $this->acquireLock("$file.lock", LOCK_SH)
			: null;

		$data = @include $file; // @ file may not exist
		if (is_array($data)) {
			[$this->classes, $this->missingClasses, $this->emptyFiles] = $data;
			return;
		}

		if ($lock) {
			flock($lock, LOCK_UN); // release shared lock so we can get exclusive
		}

		$lock = $this->acquireLock("$file.lock", LOCK_EX);

		// while waiting for exclusive lock, someone might have already created the cache
		$data = @include $file; // @ file may not exist
		if (is_array($data)) {
			[$this->classes, $this->missingClasses, $this->emptyFiles] = $data;
			return;
		}

		$this->classes = $this->missingClasses = $this->emptyFiles = [];
		$this->refreshClasses();
		$this->saveCache($lock);
		// On Windows concurrent creation and deletion of a file can cause a 'permission denied' error,
		// therefore, we will not delete the lock file. Windows is really annoying.
	}


	/**
	 * Writes the class index to the cache file atomically.
	 * @param  ?resource  $lock  An already-acquired exclusive lock, or null to acquire one.
	 */
	private function saveCache($lock = null): void
	{
		// we have to acquire a lock to be able safely rename file
		// on Linux: that another thread does not rename the same named file earlier
		// on Windows: that the file is not read by another thread
		$file = $this->generateCacheFileName();
		$lock = $lock ?: $this->acquireLock("$file.lock", LOCK_EX);
		$code = "<?php\nreturn " . var_export([$this->classes, $this->missingClasses, $this->emptyFiles], return: true) . ";\n";
		$this->atomicWrite($file, $code);
	}


	/**
	 * Atomically writes $content to $file via a temporary file and rename().
	 * On Windows rename() of a momentarily locked file intermittently fails, so it is retried briefly.
	 */
	private function atomicWrite(string $file, string $content): void
	{
		$tmp = "$file.tmp";
		if (file_put_contents($tmp, $content) !== strlen($content)) {
			$error = error_get_last()['message'] ?? '';
			@unlink($tmp); // @ file may not exist
			throw new \RuntimeException(sprintf("Unable to create '%s'. %s", $file, $error));
		}

		for ($attempt = 1; !@rename($tmp, $file); $attempt++) { // @ is escalated to exception
			if ($attempt >= 3 || PHP_OS_FAMILY !== 'Windows') {
				$error = error_get_last()['message'] ?? '';
				@unlink($tmp); // @ file may be locked
				throw new \RuntimeException(sprintf("Unable to create '%s'. %s", $file, $error));
			}
			usleep(100_000);
		}

		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($file, force: true); // @ can be restricted
		}
	}


	/**
	 * Opens a lock file and acquires a shared or exclusive lock on it.
	 * @param  LOCK_SH|LOCK_EX  $mode
	 * @return resource
	 */
	private function acquireLock(string $file, int $mode)
	{
		$handle = @fopen($file, 'w'); // @ is escalated to exception
		if (!$handle) {
			throw new \RuntimeException(sprintf("Unable to create file '%s'. %s", $file, error_get_last()['message'] ?? ''));
		} elseif (!@flock($handle, $mode)) { // @ is escalated to exception
			throw new \RuntimeException(sprintf(
				"Unable to acquire %s lock on file '%s'. %s",
				$mode & LOCK_EX ? 'exclusive' : 'shared',
				$file,
				error_get_last()['message'] ?? '',
			));
		}

		return $handle;
	}


	private function generateCacheFileName(): string
	{
		if (!$this->cacheDirectory) {
			throw new \LogicException('Set path to temporary directory using setCacheDirectory().');
		}

		return $this->cacheDirectory . '/' . hash('xxh128', serialize($this->generateCacheKey())) . '.php';
	}


	/** @return array{list<string>, list<string>, list<string>, list<string>, string} */
	protected function generateCacheKey(): array
	{
		return [$this->ignoreDirs, $this->acceptFiles, $this->scanPaths, $this->excludeDirs, 'v3'];
	}
}
