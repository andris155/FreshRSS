<?php
declare(strict_types=1);

/**
 * FreshRSS Mods Helper (YouTube Duration/Watch Time, Shorts Auto-Read, Image Proxy, and Label Display)
 *
 * Placed in app/Models/FreshRSSmods.php and autoloaded automatically as FreshRSS_FreshRSSmods.
 * Keeps mod logic isolated from FreshRSS core files so upstream updates only require re-applying
 * the minimal hook calls in:
 * - app/Models/Entry.php (Entry_mod.php)
 * - app/layout/aside_feed.phtml (aside_feed_mod.phtml)
 * - app/views/helpers/index/normal/entry_header.phtml (entry_header_mod.phtml)
 */
class FreshRSS_FreshRSSmods {
	// In-memory cache & runtime state
	/** @var array<string, mixed>|null */
	public static ?array $cache = null;
	public static bool $cache_changed = false;
	public static bool $circuit_broken = false;
	private static bool $shutdown_registered = false;
	private static bool $recent_batch_attempted = false;
	private static int $cache_file_mtime = 0;
	private static int $cache_file_size = -1;
	/** @var array<string, true> */
	private static array $deleted_cache_keys = [];
	/** @var list<array{type:string,value:int|string}>|null */
	private static ?array $normalized_channels = null;
	public static ?string $watchTime = null;
	/** @var array<string, list<string>>|null */
	public static ?array $entryLabels = null;
	private static bool $entryLabelsPreloaded = false;
	private static ?bool $hasLabels = null;

	// Reusable cURL handles for keep-alive connection pooling
	private static ?\CurlHandle $apiCurl = null;
	private static ?\CurlHandle $thumbCurl = null;
	private static int $thumb_failures = 0;
	private static int $thumb_checks = 0;
	private static float $thumb_time_spent = 0.0;
	/** @var array<string, int|false> */
	private static array $parsed_timestamps = [];
	/** @var array<string, string> */
	private static array $proxy_url_cache = [];

	public const array ZERO_DURATIONS = ['0:00', '00:00', '0:0'];
	private const int MAX_THUMB_FAILURES = 2;
	private const int MAX_THUMB_CHECKS_PER_REQUEST = 15;
	private const float MAX_THUMB_TIME_BUDGET = 3.0;
	private const int MAX_PROXY_URL_CACHE = 500;
	private const int MAX_TIMESTAMP_CACHE = 500;
	private const int WATCH_TIME_CACHE_TTL = 300;

	// Mod configuration loaded exclusively from config-mods.php
	/** @var array<string, mixed>|null */
	public static ?array $config = null;

	/** @return array<string, mixed> */
	public static function loadConfig(): array {
		if (self::$config !== null) {
			return self::$config;
		}

		$candidates = [
			defined('DATA_PATH') ? DATA_PATH . '/config-mods.php' : null,
			defined('FRESHRSS_PATH') ? FRESHRSS_PATH . '/data/config-mods.php' : null,
			defined('FRESHRSS_PATH') ? FRESHRSS_PATH . '/config-mods.php' : null,
			dirname(__DIR__, 2) . '/data/config-mods.php',
			dirname(__DIR__, 2) . '/config-mods.php',
			__DIR__ . '/config-mods.php',
		];

		foreach ($candidates as $candidate) {
			if ($candidate !== null && is_file($candidate)) {
				$loaded = include $candidate;
				if (is_array($loaded)) {
					$config = [];
					foreach ($loaded as $k => $v) {
						if (is_string($k)) {
							$config[$k] = $v;
						}
					}
					self::$config = $config;
					return self::$config;
				}
			}
		}

		self::$config = [];
		return self::$config;
	}

	public static function getApiKey(): string {
		$cfg = self::loadConfig();
		return (!empty($cfg['api_key']) && is_string($cfg['api_key'])) ? $cfg['api_key'] : 'key';
	}

	public static function isProxyEnabled(): bool {
		$cfg = self::loadConfig();
		return isset($cfg['proxy_enabled']) ? (bool)$cfg['proxy_enabled'] : true;
	}

	public static function isYoutubeImageModificationEnabled(): bool {
		$cfg = self::loadConfig();
		return isset($cfg['youtube_image_modification']) ? (bool)$cfg['youtube_image_modification'] : true;
	}

	public static function isYoutubeDurationEnabled(): bool {
		$cfg = self::loadConfig();
		return isset($cfg['youtube_duration_enabled']) ? (bool)$cfg['youtube_duration_enabled'] : true;
	}

	public static function isWatchTimeEnabled(): bool {
		if (!self::isYoutubeDurationEnabled()) {
			return false;
		}
		$cfg = self::loadConfig();
		return isset($cfg['youtube_watch_time']) ? (bool)$cfg['youtube_watch_time'] : true;
	}

	public static function getWatchTimeLimit(): int {
		$cfg = self::loadConfig();
		$limit = $cfg['youtube_watch_time_limit'] ?? 2000;
		return (is_int($limit) && $limit > 0) ? $limit : 2000;
	}

	public static function isShowEntryLabelsEnabled(): bool {
		$cfg = self::loadConfig();
		return isset($cfg['show_entry_labels']) ? (bool)$cfg['show_entry_labels'] : true;
	}

	public static function isMarkAllShortsReadEnabled(): bool {
		$cfg = self::loadConfig();
		return isset($cfg['mark_all_shorts_read']) ? (bool)$cfg['mark_all_shorts_read'] : false;
	}

	/** @return array<int|string, mixed> */
	public static function getMarkShortsReadChannels(): array {
		$cfg = self::loadConfig();
		return (isset($cfg['mark_shorts_read_channels']) && is_array($cfg['mark_shorts_read_channels']))
			? $cfg['mark_shorts_read_channels']
			: [];
	}

	public static function getProxyKey(): string {
		$cfg = self::loadConfig();
		return (!empty($cfg['proxy_key']) && is_string($cfg['proxy_key'])) ? $cfg['proxy_key'] : 'key';
	}

	public static function getProxyUrl(): string {
		$cfg = self::loadConfig();
		return (!empty($cfg['proxy_url']) && is_string($cfg['proxy_url']))
			? rtrim($cfg['proxy_url'], '/')
			: 'https://freshrss.lan/proxy';
	}

	public static function isLoggingEnabled(): bool {
		$cfg = self::loadConfig();
		return (isset($cfg['logging_enabled']) && is_bool($cfg['logging_enabled']))
			? $cfg['logging_enabled']
			: true;
	}

	public static function getMaxLogSize(): int {
		$cfg = self::loadConfig();
		return (isset($cfg['maxLogSize']) && is_int($cfg['maxLogSize']) && $cfg['maxLogSize'] > 0)
			? $cfg['maxLogSize']
			: 1024 * 1024;
	}

	public static function getCleanupInterval(): int {
		$cfg = self::loadConfig();
		return (isset($cfg['cleanup_interval']) && is_int($cfg['cleanup_interval']) && $cfg['cleanup_interval'] > 0)
			? $cfg['cleanup_interval']
			: 86400;
	}

	public static function getTtlNormal(): int {
		$cfg = self::loadConfig();
		return (isset($cfg['ttl_normal']) && is_int($cfg['ttl_normal']) && $cfg['ttl_normal'] > 0)
			? $cfg['ttl_normal']
			: 90 * 86400;
	}

	public static function getTtlShort(): int {
		$cfg = self::loadConfig();
		return (isset($cfg['ttl_short']) && is_int($cfg['ttl_short']) && $cfg['ttl_short'] > 0)
			? $cfg['ttl_short']
			: 86400;
	}

	public static function getTtlError(): int {
		$cfg = self::loadConfig();
		return (isset($cfg['ttl_error']) && is_int($cfg['ttl_error']) && $cfg['ttl_error'] > 0)
			? $cfg['ttl_error']
			: 3600;
	}

	public static function getCacheMaxItems(): int {
		$cfg = self::loadConfig();
		return (isset($cfg['cache_max_items']) && is_int($cfg['cache_max_items']) && $cfg['cache_max_items'] > 0)
			? $cfg['cache_max_items']
			: 5000;
	}

	public static function getCacheFile(): string {
		if (defined('CACHE_PATH')) {
			return CACHE_PATH . '/youtube.json';
		}
		if (defined('DATA_PATH')) {
			return DATA_PATH . '/cache/youtube.json';
		}
		return dirname(__DIR__, 2) . '/data/cache/youtube.json';
	}

	public static function getLogFile(): string {
		if (defined('CACHE_PATH')) {
			return CACHE_PATH . '/youtube_api.log';
		}
		if (defined('DATA_PATH')) {
			return DATA_PATH . '/cache/youtube_api.log';
		}
		return dirname(__DIR__, 2) . '/data/cache/youtube_api.log';
	}

	public static function getWatchTimeFile(): string {
		$suffix = '';
		if (class_exists('Minz_User', false)) {
			$user = Minz_User::name();
			if ($user !== null && $user !== '') {
				$suffix = '_' . substr(hash('sha256', $user), 0, 12);
			}
		}
		if (defined('CACHE_PATH')) {
			return CACHE_PATH . '/youtube_watchtime' . $suffix . '.json';
		}
		if (defined('DATA_PATH')) {
			return DATA_PATH . '/cache/youtube_watchtime' . $suffix . '.json';
		}
		return dirname(__DIR__, 2) . '/data/cache/youtube_watchtime' . $suffix . '.json';
	}

	// ==========================================
	// CACHE MANAGEMENT (Leak-Proof & Atomic)
	// ==========================================
	public static function initCache(): void {
		if (self::$cache !== null) {
			return;
		}

		self::loadConfig();

		$file = self::getCacheFile();
		if (is_file($file)) {
			$fp = @fopen($file, 'rb');
			if ($fp !== false) {
				$locked = flock($fp, LOCK_SH);
				$stat = fstat($fp);
				if (is_array($stat)) {
					self::$cache_file_mtime = (int)$stat['mtime'];
					self::$cache_file_size = (int)$stat['size'];
				}
				$raw = stream_get_contents($fp);
				if ($locked) {
					flock($fp, LOCK_UN);
				}
				fclose($fp);
				$decoded = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
				self::$cache = is_array($decoded) ? $decoded : [];
			}
		} else {
			self::$cache_file_mtime = 0;
			self::$cache_file_size = 0;
		}

		if (!is_array(self::$cache)) {
			self::$cache = [];
		}

		if (!self::$shutdown_registered) {
			self::$shutdown_registered = true;
			register_shutdown_function(static function (): void {
				FreshRSS_FreshRSSmods::saveCache();
				FreshRSS_FreshRSSmods::closeCurlHandles();
			});
		}
	}

	public static function closeCurlHandles(): void {
		self::$apiCurl = null;
		self::$thumbCurl = null;
	}

	private static function toInt(mixed $val, int $default = 0): int {
		return (is_int($val) || is_float($val) || is_numeric($val)) ? (int)$val : $default;
	}

	private static function toStr(mixed $val, string $default = ''): string {
		return (is_string($val) || is_int($val) || is_float($val)) ? (string)$val : $default;
	}

	/**
	 * Check whether a cache entry contains video metadata (duration, premiere, or API error).
	 */
	private static function hasVideoDetails(mixed $item): bool {
		return is_array($item) && (
			array_key_exists('duration', $item)
			|| !empty($item['premiere'])
			|| !empty($item['api_error'])
		);
	}

	/**
	 * Check whether a cache entry has video metadata that has not expired.
	 */
	private static function isCacheEntryFresh(mixed $item, int $now, int $ttlNormal, int $ttlShort, int $ttlError): bool {
		if (!self::hasVideoDetails($item) || !is_array($item)) {
			return false;
		}
		$age = $now - self::toInt($item['timestamp'] ?? 0);
		$ttl = self::getItemTtl($item, $ttlNormal, $ttlShort, $ttlError);
		return $age < $ttl;
	}

	/**
	 * Fetch YouTube video IDs from recent entries using EntryDAO::listWhere().
	 *
	 * @return list<string>
	 */
	private static function fetchRecentVideoIds(int $limit, bool $unreadOnly = false): array {
		if ($limit <= 0 || !class_exists('FreshRSS_Factory', false)) {
			return [];
		}

		$vids = [];
		try {
			$entryDAO = FreshRSS_Factory::createEntryDao();
			$state = ($unreadOnly && class_exists('FreshRSS_Entry', false))
				? FreshRSS_Entry::STATE_NOT_READ
				: (class_exists('FreshRSS_Entry', false) ? FreshRSS_Entry::STATE_ALL : 0);
			foreach ($entryDAO->listWhere('a', 0, state: $state, limit: $limit) as $entry) {
				if ($entry instanceof FreshRSS_Entry) {
					$vid = self::extractVideoId($entry->link()) ?? self::extractVideoId($entry->guid());
					if ($vid !== null) {
						$vids[$vid] = true;
					}
				}
			}
		} catch (\Throwable) {
			return [];
		}

		return array_keys($vids);
	}

	/**
	 * Determine the effective TTL in seconds for a cache row.
	 *
	 * @param array<mixed, mixed> $item
	 */
	private static function getItemTtl(array $item, int $ttlNormal, int $ttlShort, int $ttlError): int {
		if (!empty($item['api_error'])) {
			return $ttlError;
		}
		$dur = $item['duration'] ?? null;
		if (
			$dur === false
			|| !empty($item['premiere'])
			|| (!empty($item['liveBroadcastContent']) && $item['liveBroadcastContent'] === 'upcoming')
			|| !empty($item['scheduledStartTime'])
			|| (is_string($dur) && in_array($dur, self::ZERO_DURATIONS, true))
		) {
			return $ttlShort;
		}
		return $ttlNormal;
	}

	public static function pruneCache(int $max_items = 0): void {
		if (!is_array(self::$cache)) {
			return;
		}
		if ($max_items <= 0) {
			$max_items = self::getCacheMaxItems();
		}

		// Fast path: cache cannot exceed max_items (plus internal __ metadata keys)
		if (count(self::$cache) <= $max_items) {
			return;
		}

		// Skip internal metadata keys (e.g. __last_cleanup, __watch_time)
		$timestamps = [];
		foreach (self::$cache as $key => $row) {
			$keyStr = (string)$key;
			if (str_starts_with($keyStr, '__')) {
				continue;
			}
			$timestamps[$keyStr] = self::toInt(is_array($row) ? ($row['timestamp'] ?? 0) : 0);
		}

		if (count($timestamps) > $max_items) {
			asort($timestamps, SORT_NUMERIC);
			$toRemove = count($timestamps) - $max_items;
			foreach ($timestamps as $prunedKey => $_ts) {
				if ($toRemove-- <= 0) {
					break;
				}
				unset(self::$cache[$prunedKey]);
				self::$deleted_cache_keys[(string)$prunedKey] = true;
			}
			self::$cache_changed = true;
		}
	}

	public static function cleanCache(bool $force = false): void {
		if (!is_array(self::$cache)) {
			return;
		}

		$now = time();
		$last_cleanup = self::toInt(self::$cache['__last_cleanup'] ?? 0);
		$cleanup_interval = self::getCleanupInterval();

		if (!$force && ($now - $last_cleanup) < $cleanup_interval) {
			return;
		}

		$ttl_normal = self::getTtlNormal();
		$ttl_short = self::getTtlShort();
		$ttl_error = self::getTtlError();

		foreach (self::$cache as $key => $row) {
			$keyStr = (string)$key;
			if (str_starts_with($keyStr, '__')) {
				continue;
			}
			if (!is_array($row) || empty($row['timestamp'])) {
				unset(self::$cache[$key]);
				self::$deleted_cache_keys[$keyStr] = true;
				self::$cache_changed = true;
				continue;
			}

			$age = $now - self::toInt($row['timestamp']);
			$ttl = self::getItemTtl($row, $ttl_normal, $ttl_short, $ttl_error);

			if ($age > $ttl) {
				unset(self::$cache[$key]);
				self::$deleted_cache_keys[$keyStr] = true;
				self::$cache_changed = true;
			}
		}

		// Enforce maximum cache capacity (LRU pruning) to prevent unbounded memory growth
		self::pruneCache();

		self::$cache['__last_cleanup'] = $now;
		self::$cache_changed = true;
	}

	private static function writeFileAtomic(string $file, string $contents): bool {
		$dir = dirname($file);
		if (!is_dir($dir)) {
			@mkdir($dir, 0777, true);
		}
		$tmpFile = $file . '.tmp.' . getmypid() . '.' . mt_rand(1000, 999999);
		$fp = @fopen($tmpFile, 'wb');
		if ($fp === false) {
			return false;
		}
		$written = fwrite($fp, $contents);
		$flushed = ($written !== false && $written === strlen($contents)) && fflush($fp);
		fclose($fp);
		if (!$flushed || !@rename($tmpFile, $file)) {
			@unlink($tmpFile);
			return false;
		}
		return true;
	}

	public static function saveCache(): void {
		if (!self::$cache_changed || !is_array(self::$cache)) {
			return;
		}

		$file = self::getCacheFile();
		$dir = dirname($file);
		if (!is_dir($dir)) {
			@mkdir($dir, 0777, true);
		}

		$lockFp = @fopen($file . '.lock', 'c+');
		if ($lockFp === false) {
			return;
		}

		$locked = flock($lockFp, LOCK_EX);
		clearstatcache(true, $file);
		$stat = is_file($file) ? @stat($file) : false;
		$diskUnchanged = (
			($stat === false && self::$cache_file_size <= 0)
			|| (is_array($stat) && self::$cache_file_size >= 0 && (
				((int)$stat['size'] === 0 && self::$cache_file_size === 0)
				|| ((int)$stat['mtime'] === self::$cache_file_mtime && (int)$stat['size'] === self::$cache_file_size)
			))
		);
		if (!$diskUnchanged && is_array($stat)) {
			$onDiskRaw = @file_get_contents($file);
			if (is_string($onDiskRaw) && $onDiskRaw !== '') {
				$onDisk = json_decode($onDiskRaw, true);
				if (is_array($onDisk)) {
					foreach ($onDisk as $k => $v) {
						$keyStr = (string)$k;
						if (isset(self::$deleted_cache_keys[$keyStr])) {
							continue;
						}
						if (!isset(self::$cache[$k])) {
							self::$cache[$k] = $v;
						} elseif (!str_starts_with($keyStr, '__') && is_array($v) && is_array(self::$cache[$k])) {
							$diskTs = self::toInt($v['timestamp'] ?? 0);
							$memTs = self::toInt(self::$cache[$k]['timestamp'] ?? 0);
							$diskHasDetails = self::hasVideoDetails($v);
							$memHasDetails = self::hasVideoDetails(self::$cache[$k]);
							if ($diskTs > $memTs) {
								if (!$diskHasDetails && $memHasDetails) {
									if (isset($v['thumbnail'])) {
										self::$cache[$k]['thumbnail'] = $v['thumbnail'];
									}
								} else {
									if (!isset($v['thumbnail']) && isset(self::$cache[$k]['thumbnail'])) {
										$v['thumbnail'] = self::$cache[$k]['thumbnail'];
									}
									self::$cache[$k] = $v;
								}
							} elseif ($diskTs === $memTs && $diskHasDetails && !$memHasDetails) {
								self::$cache[$k] = array_merge(self::$cache[$k], $v);
							} elseif (!isset(self::$cache[$k]['thumbnail']) && isset($v['thumbnail'])) {
								self::$cache[$k]['thumbnail'] = $v['thumbnail'];
							}
						}
					}
				}
				unset($onDisk);
			}
			unset($onDiskRaw);
		}

		$prevCleanup = self::toInt(self::$cache['__last_cleanup'] ?? 0);
		self::cleanCache();
		if (self::toInt(self::$cache['__last_cleanup'] ?? 0) === $prevCleanup) {
			self::pruneCache();
		}

		$saved = false;
		$json = json_encode(self::$cache, JSON_UNESCAPED_SLASHES);
		if (is_string($json)) {
			if (self::writeFileAtomic($file, $json)) {
				$saved = true;
				clearstatcache(true, $file);
				$newStat = @stat($file);
				if (is_array($newStat)) {
					self::$cache_file_mtime = (int)$newStat['mtime'];
					self::$cache_file_size = (int)$newStat['size'];
				}
			}
			unset($json);
		}
		if ($locked) {
			flock($lockFp, LOCK_UN);
		}
		if ($saved) {
			self::$cache_changed = false;
			self::$deleted_cache_keys = [];
		}
		fclose($lockFp);
	}

	// ==========================================
	// LOGGING & API CALLS
	// ==========================================
	public static function logApi(string $vid, string $status, string $url, int $bytes): void {
		if (!self::isLoggingEnabled()) {
			return;
		}

		$logFile = self::getLogFile();
		$logDir = dirname($logFile);
		if (!is_dir($logDir)) {
			@mkdir($logDir, 0777, true);
		}
		$maxLogSize = self::getMaxLogSize();

		clearstatcache(true, $logFile);
		$logSize = @filesize($logFile);
		if ($logSize !== false && $logSize > $maxLogSize) {
			@rename($logFile, $logFile . '.old');
		}

		$cleanUrl = preg_replace('/([?&]key=)[^&]+/', '$1***', $url) ?? $url;
		$entry = date('Y-m-d H:i:s') . " | VideoID: {$vid} | Status: {$status} | URL: {$cleanUrl} | Bytes: {$bytes}\n";
		@file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
	}

	public static function fetchApi(string $url, string $vid): ?string {
		if ($url === '' || self::$circuit_broken) {
			return null;
		}

		$response = null;
		$status = 'FAIL';
		$bytes = 0;

		if (function_exists('curl_init')) {
			if (!(self::$apiCurl instanceof \CurlHandle)) {
				$ch = curl_init();
				if ($ch !== false) {
					curl_setopt_array($ch, [
						CURLOPT_RETURNTRANSFER => true,
						CURLOPT_CONNECTTIMEOUT => 2,
						CURLOPT_TIMEOUT => 4,
						CURLOPT_FOLLOWLOCATION => true,
						CURLOPT_MAXREDIRS => 2,
						CURLOPT_SSL_VERIFYPEER => true,
						CURLOPT_SSL_VERIFYHOST => 2,
						CURLOPT_USERAGENT => 'FreshRSS/YouTubeFetcher',
						CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
						CURLOPT_TCP_KEEPALIVE => 1,
						CURLOPT_TCP_KEEPIDLE => 60,
						CURLOPT_TCP_KEEPINTVL => 30,
						CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
					]);
					self::$apiCurl = $ch;
				}
			}
			$ch = self::$apiCurl;
			if ($ch instanceof \CurlHandle) {
				curl_setopt($ch, CURLOPT_URL, $url);
				$result = curl_exec($ch);
				$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

				if ($result !== false && $httpCode === 200) {
					$response = (string)$result;
					$status = 'OK';
					$bytes = strlen($response);
				} elseif ($httpCode === 403 || $httpCode === 429) {
					self::$circuit_broken = true;
					$status = 'FORBIDDEN_' . $httpCode;
				} elseif ($result === false) {
					$status = 'CURL_ERROR';
				} else {
					$status = 'HTTP_' . $httpCode;
				}
			} else {
				$status = 'CURL_ERROR';
			}
		} else {
			$context = stream_context_create([
				'http' => [
					'timeout' => 3.0,
					'ignore_errors' => true,
					'header' => "User-Agent: FreshRSS/YouTubeFetcher\r\n",
				],
			]);
			$result = @file_get_contents($url, false, $context);
			$httpCode = 0;
			$headers = http_get_last_response_headers();
			if (is_array($headers)) {
				foreach ($headers as $header) {
					if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $header, $hm)) {
						$httpCode = (int)$hm[1];
					}
				}
			}
			if ($result !== false && $httpCode === 200) {
				$response = (string)$result;
				$status = 'OK';
				$bytes = strlen($response);
			} elseif ($httpCode === 403 || $httpCode === 429) {
				self::$circuit_broken = true;
				$status = 'FORBIDDEN_' . $httpCode;
			} elseif ($result === false) {
				$status = 'FETCH_ERROR';
			} else {
				$status = 'HTTP_' . $httpCode;
			}
		}

		self::logApi($vid, $status, $url, $bytes);

		return $response;
	}

	// ==========================================
	// THUMBNAILS & PROXY
	// ==========================================
	public static function getThumbnailVariant(string $vid, string $cdn = 'i'): string {
		if (!self::isYoutubeImageModificationEnabled()) {
			return 'mqdefault';
		}

		self::initCache();

		if (isset(self::$cache[$vid]) && is_array(self::$cache[$vid]) && !empty(self::$cache[$vid]['thumbnail']) && is_string(self::$cache[$vid]['thumbnail'])) {
			return self::$cache[$vid]['thumbnail'];
		}

		if (
			self::$thumb_failures >= self::MAX_THUMB_FAILURES
			|| self::$thumb_checks >= self::MAX_THUMB_CHECKS_PER_REQUEST
			|| self::$thumb_time_spent >= self::MAX_THUMB_TIME_BUDGET
		) {
			return 'mqdefault';
		}
		self::$thumb_checks++;

		$hq720 = "https://{$cdn}.ytimg.com/vi/{$vid}/hq720.jpg";
		$variant = 'mqdefault';
		$probeStart = microtime(true);

		try {
			if (function_exists('curl_init')) {
				if (!(self::$thumbCurl instanceof \CurlHandle)) {
					$ch = curl_init();
					if ($ch !== false) {
						curl_setopt_array($ch, [
							CURLOPT_NOBODY => true,
							CURLOPT_RETURNTRANSFER => true,
							CURLOPT_CONNECTTIMEOUT => 1,
							CURLOPT_TIMEOUT => 2,
							CURLOPT_FOLLOWLOCATION => true,
							CURLOPT_MAXREDIRS => 2,
							CURLOPT_USERAGENT => 'FreshRSS/ThumbCheck',
							CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
							CURLOPT_TCP_KEEPALIVE => 1,
							CURLOPT_TCP_KEEPIDLE => 60,
							CURLOPT_TCP_KEEPINTVL => 30,
							CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
						]);
						self::$thumbCurl = $ch;
					}
				}
				$ch = self::$thumbCurl;
				if ($ch instanceof \CurlHandle) {
					curl_setopt($ch, CURLOPT_URL, $hq720);
					$execResult = curl_exec($ch);
					if ($execResult === false) {
						self::$thumb_failures++;
						return 'mqdefault';
					}
					$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
					if ($httpCode === 0 || $httpCode === 429 || $httpCode >= 500) {
						self::$thumb_failures++;
						return 'mqdefault';
					}
					self::$thumb_failures = 0;
					$contentLength = (int)curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);

					if ($httpCode === 200 && ($contentLength > 2000 || $contentLength === -1)) {
						$variant = 'hq720';
					}
				}
			} else {
				$context = stream_context_create([
					'http' => [
						'timeout' => 1.0,
						'ignore_errors' => true,
						'header' => "User-Agent: FreshRSS/ThumbCheck\r\n",
					],
				]);
				$chunk = @file_get_contents($hq720, false, $context, 0, 4096);
				if ($chunk === false) {
					self::$thumb_failures++;
					return 'mqdefault';
				}
				self::$thumb_failures = 0;
				if (strlen($chunk) > 0) {
					$size = function_exists('getimagesizefromstring') ? @getimagesizefromstring($chunk) : false;
					if ($size !== false && !($size[0] === 120 && $size[1] === 90)) {
						$variant = 'hq720';
					}
				}
			}
		} finally {
			self::$thumb_time_spent += microtime(true) - $probeStart;
		}

		if (!isset(self::$cache[$vid]) || !is_array(self::$cache[$vid])) {
			self::$cache[$vid] = [];
		}
		self::$cache[$vid]['thumbnail'] = $variant;
		if (empty(self::$cache[$vid]['timestamp'])) {
			self::$cache[$vid]['timestamp'] = time();
		}
		self::$cache_changed = true;

		return $variant;
	}

	public static function proxyUrl(string $url): string {
		if ($url === '' || str_starts_with($url, 'data:')) {
			return $url;
		}

		if (isset(self::$proxy_url_cache[$url])) {
			return self::$proxy_url_cache[$url];
		}

		$origUrl = $url;
		if (str_starts_with($url, '//')) {
			$url = 'https:' . $url;
		} elseif (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
			return $url;
		}

		$isProxy = self::isProxyEnabled();
		$isYtMod = self::isYoutubeImageModificationEnabled();

		// If both proxy and YouTube image modification are disabled, return original URL as-is
		if (!$isProxy && !$isYtMod) {
			return $url;
		}

		$targetUrl = $url;

		// YouTube thumbnail replacement (upgrades to hq720 variant if available, cached in youtube.json)
		if ($isYtMod && (str_contains($url, 'ytimg.com') || str_contains($url, 'img.youtube.com')) && preg_match('#^https?://(?:(i\d*)\.ytimg\.com|img\.youtube\.com)/vi(?:_webp)?/([a-zA-Z0-9_-]{11})/(?:hqdefault|maxresdefault|sddefault|mqdefault|default|0)\.(?:jpg|webp)(?:\?.*)?$#i', $url, $m)) {
			$cdn = (!empty($m[1])) ? $m[1] : 'i';
			$vid = $m[2];
			$variant = self::getThumbnailVariant($vid, $cdn);
			$targetUrl = "https://{$cdn}.ytimg.com/vi/{$vid}/{$variant}.jpg";
		}

		// If proxy is disabled, return target URL directly (with or without YouTube thumbnail modification)
		if (!$isProxy) {
			$result = $targetUrl;
		} else {
			$proxyUrl = self::getProxyUrl();
			$proxyKey = self::getProxyKey();

			// Prevent double-proxying
			if ($proxyUrl === '' || str_starts_with($targetUrl, $proxyUrl) || ($proxyKey !== '' && str_contains($targetUrl, 'key=' . $proxyKey))) {
				$result = $targetUrl;
			} else {
				// Proxy the target URL
				$result = "{$proxyUrl}?key={$proxyKey}&url={$targetUrl}";
			}
		}

		if (count(self::$proxy_url_cache) >= self::MAX_PROXY_URL_CACHE) {
			self::$proxy_url_cache = array_slice(
				self::$proxy_url_cache,
				intdiv(self::MAX_PROXY_URL_CACHE, 2),
				null,
				true
			);
		}
		self::$proxy_url_cache[$origUrl] = $result;

		return $result;
	}

	public static function extractVideoId(string $link): ?string {
		if (strlen($link) < 11) {
			return null;
		}
		$hasYoutu = stripos($link, 'youtu') !== false;
		$hasYtPrefix = stripos($link, 'yt:') !== false;
		$hasYtimg = stripos($link, 'ytimg') !== false;
		if (!$hasYoutu && !$hasYtPrefix && !$hasYtimg) {
			return (strlen($link) === 11 && preg_match('/^[a-zA-Z0-9_-]{11}$/', $link)) ? $link : null;
		}
		if ($hasYtPrefix && preg_match('/(?:^|:)yt:video:([a-zA-Z0-9_-]{11})/i', $link, $m)) {
			return $m[1];
		}
		if ($hasYtimg && preg_match('/(?:ytimg\.com|img\.youtube\.com)\/vi(?:_webp)?\/([a-zA-Z0-9_-]{11})/i', $link, $m)) {
			return $m[1];
		}
		if ($hasYoutu && preg_match('/(?:youtu\.be\/|youtube(?:-nocookie)?\.com\/(?:embed\/|v\/|shorts\/|live\/|watch\?(?:.*(?:&|&amp;))?v=))([a-zA-Z0-9_-]{11})/i', $link, $m)) {
			return $m[1];
		}
		return null;
	}

	// ==========================================
	// YOUTUBE VIDEO DETAILS & RENDERING
	// ==========================================

	/**
	 * @return array{duration:string,is_live:bool,premiere:bool,not_found:bool,scheduled_start:string|false,scheduled_ts:int|false,upcoming:bool}|null
	 */
	public static function getDetails(FreshRSS_Entry $entry): ?array {
		if (!self::isYoutubeDurationEnabled()) {
			return null;
		}

		$link = $entry->link();
		$vid = self::extractVideoId($link);
		if ($vid === null) {
			$guid = $entry->guid();
			if ($guid !== $link) {
				$vid = self::extractVideoId($guid);
			}
		}
		if ($vid === null) {
			return null;
		}

		self::initCache();
		$now = time();

		$ttl_normal = self::getTtlNormal();
		$ttl_short = self::getTtlShort();
		$ttl_error = self::getTtlError();

		$cachedItem = self::$cache[$vid] ?? null;
		if (self::hasVideoDetails($cachedItem) && is_array($cachedItem)) {
			$age = $now - self::toInt($cachedItem['timestamp'] ?? 0);
			$ttl = self::getItemTtl($cachedItem, $ttl_normal, $ttl_short, $ttl_error);

			if ($age < $ttl) {
				if (
					!empty($cachedItem['api_error'])
					&& !array_key_exists('duration', $cachedItem)
					&& empty($cachedItem['premiere'])
				) {
					return null;
				}
				return self::formatItemDetails($cachedItem, $now);
			}
		}

		if (self::$circuit_broken) {
			return null;
		}

		$candidates = [$vid];
		if (!self::$recent_batch_attempted) {
			self::$recent_batch_attempted = true;
			foreach (self::fetchRecentVideoIds(50) as $cand) {
				if ($cand !== $vid && !self::isCacheEntryFresh(self::$cache[$cand] ?? null, $now, $ttl_normal, $ttl_short, $ttl_error)) {
					$candidates[] = $cand;
					if (count($candidates) >= 50) {
						break;
					}
				}
			}
		}

		self::fetchBatch($candidates);

		if (!isset(self::$cache[$vid]) || !is_array(self::$cache[$vid])) {
			return null;
		}

		$item = self::$cache[$vid];
		if (!empty($item['api_error']) && !array_key_exists('duration', $item) && empty($item['premiere'])) {
			return null;
		}

		return self::formatItemDetails($item, $now);
	}

	/**
	 * Format cached video metadata into standard return array.
	 *
	 * @param array<mixed,mixed> $item
	 * @param int $now
	 * @return array{duration:string,is_live:bool,premiere:bool,not_found:bool,scheduled_start:string|false,scheduled_ts:int|false,upcoming:bool}
	 */
	private static function formatItemDetails(array $item, int $now): array {
		$cached_dur = $item['duration'] ?? null;
		$is_not_found = ($cached_dur === false);
		$is_premiere = !empty($item['premiere']);
		$is_live = is_string($cached_dur) && in_array($cached_dur, self::ZERO_DURATIONS, true);
		$raw_upcoming = !empty($item['liveBroadcastContent']) && $item['liveBroadcastContent'] === 'upcoming';

		$sched = false;
		$sched_time = false;
		if (!empty($item['scheduledStartTime']) && is_string($item['scheduledStartTime'])) {
			$rawSched = $item['scheduledStartTime'];
			if (array_key_exists($rawSched, self::$parsed_timestamps)) {
				$sched_time = self::$parsed_timestamps[$rawSched];
			} else {
				$sched_time = strtotime($rawSched);
				if (count(self::$parsed_timestamps) >= self::MAX_TIMESTAMP_CACHE) {
					self::$parsed_timestamps = array_slice(
						self::$parsed_timestamps,
						intdiv(self::MAX_TIMESTAMP_CACHE, 2),
						null,
						true
					);
				}
				self::$parsed_timestamps[$rawSched] = $sched_time;
			}
		}

		$is_upcoming = false;
		if ($sched_time !== false) {
			if ($sched_time > $now) {
				$sched = $item['scheduledStartTime'];
				$is_upcoming = true;
			} else {
				// Scheduled start time has passed -> video has started (live or premiere)
				if (!$is_premiere) {
					$is_live = true;
				}
			}
		} elseif ($raw_upcoming) {
			// Upcoming, but scheduled start time is unknown
			$is_upcoming = true;
		}

		return [
			'duration' => is_string($cached_dur) ? $cached_dur : '',
			'is_live' => $is_live,
			'premiere' => $is_premiere,
			'not_found' => $is_not_found,
			'scheduled_start' => $sched,
			'scheduled_ts' => ($sched !== false) ? $sched_time : false,
			'upcoming' => $is_upcoming,
		];
	}

	/**
	 * Parse a single YouTube API video item and update in-memory cache row.
	 *
	 * @param array<mixed,mixed> $videoItem
	 * @param int $now
	 * @return array<string,mixed> Cache row
	 */
	public static function parseVideoItem(array $videoItem, int $now): array {
		$vid = self::toStr($videoItem['id'] ?? '');
		$content = (array)($videoItem['contentDetails'] ?? []);
		$snippet = (array)($videoItem['snippet'] ?? []);
		$liveDetails = (array)($videoItem['liveStreamingDetails'] ?? []);

		$cacheRow = (isset(self::$cache[$vid]) && is_array(self::$cache[$vid])) ? self::$cache[$vid] : [];
		$cacheRow['timestamp'] = $now;
		unset($cacheRow['api_error']);

		// 1. Duration parsing
		$duration = '';
		$is_premiere = false;
		$is_live = false;

		if (!isset($content['duration'])) {
			$is_premiere = true;
			$cacheRow['premiere'] = true;
		} else {
			try {
				$interval = new DateInterval(self::toStr($content['duration']));
				$days = ($interval->y * 365) + ($interval->m * 30) + $interval->d;
				$hours = $interval->h + ($days * 24);
				$duration = $hours > 0
					? sprintf('%d:%02d:%02d', $hours, $interval->i, $interval->s)
					: sprintf('%d:%02d', $interval->i, $interval->s);
			} catch (\Throwable) {
				$duration = '0:00';
			}

			$cacheRow['duration'] = $duration;
			if (in_array($duration, self::ZERO_DURATIONS, true)) {
				$is_live = true;
			} else {
				unset($cacheRow['premiere'], $cacheRow['scheduledStartTime'], $cacheRow['actualStartTime'], $cacheRow['liveBroadcastContent']);
			}
		}

		// 2. Premiere / Live Stream details
		if ($is_live || $is_premiere) {
			$sched_start = false;
			if (!empty($liveDetails['scheduledStartTime']) && !isset($liveDetails['actualStartTime'])) {
				$sched_start = self::toStr($liveDetails['scheduledStartTime']);
			} elseif (!empty($cacheRow['scheduledStartTime']) && !isset($liveDetails['actualStartTime']) && empty($cacheRow['actualStartTime'])) {
				$sched_start = $cacheRow['scheduledStartTime'];
			}

			if (!empty($liveDetails['actualStartTime'])) {
				$cacheRow['actualStartTime'] = self::toStr($liveDetails['actualStartTime']);
				$is_upcoming = false;
			} elseif (!empty($cacheRow['actualStartTime'])) {
				$is_upcoming = false;
			} else {
				$is_upcoming = (!empty($snippet['liveBroadcastContent']) && $snippet['liveBroadcastContent'] === 'upcoming')
					|| (!empty($cacheRow['liveBroadcastContent']) && $cacheRow['liveBroadcastContent'] === 'upcoming');
			}

			$cacheRow['scheduledStartTime'] = $sched_start;
			$cacheRow['liveBroadcastContent'] = $is_upcoming ? 'upcoming' : ($is_live ? 'live' : false);
		}

		// 3. Zero-HTTP Thumbnail Derivation
		if (self::isYoutubeImageModificationEnabled() && isset($snippet['thumbnails']) && is_array($snippet['thumbnails'])) {
			$cacheRow['thumbnail'] = isset($snippet['thumbnails']['maxres']) ? 'hq720' : 'mqdefault';
		}

		return $cacheRow;
	}

	/**
	 * Batch fetch metadata for multiple YouTube video IDs in chunks of up to 50.
	 *
	 * @param list<string> $vids
	 */
	public static function fetchBatch(array $vids): void {
		if (empty($vids) || self::$circuit_broken) {
			return;
		}

		$apiKey = static::getApiKey();
		if ($apiKey === '' || $apiKey === 'key') {
			return;
		}

		self::initCache();
		$now = time();
		$ttl_normal = self::getTtlNormal();
		$ttl_short = self::getTtlShort();
		$ttl_error = self::getTtlError();

		// Deduplicate and filter out unexpired cached IDs that already have video details
		$toFetch = [];
		foreach (array_unique($vids) as $vid) {
			if (!is_string($vid) || strlen($vid) !== 11) {
				continue;
			}
			$item = self::$cache[$vid] ?? null;
			if (self::isCacheEntryFresh($item, $now, $ttl_normal, $ttl_short, $ttl_error)) {
				continue;
			}
			$toFetch[] = $vid;
		}

		if (empty($toFetch)) {
			return;
		}

		// Process in chunks of 50 (YouTube Data API limit per call)
		$chunks = array_chunk($toFetch, 50);
		foreach ($chunks as $chunk) {
			if (self::$circuit_broken) {
				break;
			}

			$idList = implode(',', $chunk);
			$apiUrl = "https://www.googleapis.com/youtube/v3/videos?id={$idList}&part=contentDetails,liveStreamingDetails,snippet&key={$apiKey}";
			$response = static::fetchApi($apiUrl, count($chunk) === 1 ? $chunk[0] : 'batch_' . count($chunk));

			if ($response === null || $response === '') {
				foreach ($chunk as $vid) {
					if (!isset(self::$cache[$vid]) || !is_array(self::$cache[$vid])) {
						self::$cache[$vid] = [];
					}
					self::$cache[$vid]['api_error'] = true;
					self::$cache[$vid]['timestamp'] = $now;
				}
				self::$cache_changed = true;
				continue;
			}

			$data = json_decode($response, true);
			unset($response);

			$errCode = 0;
			$isApiError = !is_array($data);
			if (!$isApiError && isset($data['error'])) {
				$isApiError = true;
				if (is_array($data['error'])) {
					$errCode = self::toInt($data['error']['code'] ?? 0);
				}
			}

			if ($isApiError) {
				if ($errCode === 403 || $errCode === 429) {
					self::$circuit_broken = true;
				}
				foreach ($chunk as $vid) {
					if (!isset(self::$cache[$vid]) || !is_array(self::$cache[$vid])) {
						self::$cache[$vid] = [];
					}
					self::$cache[$vid]['api_error'] = true;
					self::$cache[$vid]['timestamp'] = $now;
				}
				self::$cache_changed = true;
				continue;
			}

			$returnedVids = [];
			if (!empty($data['items']) && is_array($data['items'])) {
				foreach ($data['items'] as $videoItem) {
					if (!is_array($videoItem) || empty($videoItem['id'])) {
						continue;
					}
					$vid = self::toStr($videoItem['id']);
					$returnedVids[$vid] = true;
					self::$cache[$vid] = self::parseVideoItem($videoItem, $now);
				}
			}
			unset($data);

			// Any ID requested but not returned by YouTube is not found (deleted/private)
			foreach ($chunk as $vid) {
				if (!isset($returnedVids[$vid])) {
					if (!isset(self::$cache[$vid]) || !is_array(self::$cache[$vid])) {
						self::$cache[$vid] = [];
					}
					self::$cache[$vid]['duration'] = false;
					self::$cache[$vid]['timestamp'] = $now;
					unset(self::$cache[$vid]['api_error']);
				}
			}

			self::$cache_changed = true;
		}

		self::pruneCache();
	}

	/**
	 * Render YouTube duration or status badge if the entry is a YouTube video.
	 *
	 * @param FreshRSS_Entry $entry
	 * @param array{duration:string,is_live:bool,premiere:bool,not_found:bool,scheduled_start:string|false,scheduled_ts:int|false,upcoming:bool}|null|false $details
	 *        Optional pre-fetched result from getDetails(). Pass false (default) to fetch automatically.
	 * @return bool True if a YouTube badge was rendered, false if not a YouTube entry.
	 */
	public static function renderDuration(FreshRSS_Entry $entry, array|null|false $details = false): bool {
		$yt = ($details === false) ? self::getDetails($entry) : $details;
		if ($yt === null) {
			return false;
		}

		if ($yt['not_found']) {
			echo '<div class="duration summary">Duration not found</div>';
			return true;
		}
		if ($yt['scheduled_start']) {
			$ts = $yt['scheduled_ts'];
			$formatted = ($ts !== false) ? date('Y-m-d H:i', $ts) : 'Unknown';
			$prefix = $yt['premiere'] ? 'Premiere' : 'Live';
			echo '<div class="duration summary">' . $prefix . ' scheduled: ' . $formatted . '</div>';
			return true;
		}
		if ($yt['upcoming']) {
			$prefix = $yt['premiere'] ? 'Premiere' : 'Live';
			echo '<div class="duration summary">' . $prefix . ' scheduled: Unknown</div>';
			return true;
		}
		if ($yt['duration'] !== '' && !$yt['is_live']) {
			echo '<div class="duration summary">' . htmlspecialchars($yt['duration'], ENT_COMPAT, 'UTF-8') . '</div>';
			return true;
		}
		if ($yt['premiere']) {
			echo '<div class="duration summary">Premiere</div>';
			return true;
		}
		if ($yt['is_live']) {
			echo '<div class="duration summary">Live</div>';
			return true;
		}

		return false;
	}

	/**
	 * Convert a YouTube duration string (H:MM:SS, M:SS, SS) to total seconds.
	 *
	 * @param string $dur
	 * @return int Total seconds, or 0 if invalid or zero-duration.
	 */
	public static function durationToSeconds(string $dur): int {
		$dur = trim($dur);
		if ($dur === '' || in_array($dur, self::ZERO_DURATIONS, true)) {
			return 0;
		}
		$parts = explode(':', $dur);
		$count = count($parts);
		foreach ($parts as $p) {
			if (!ctype_digit($p)) {
				return 0;
			}
		}
		if ($count === 3) {
			return ((int)$parts[0] * 3600) + ((int)$parts[1] * 60) + (int)$parts[2];
		}
		if ($count === 2) {
			return ((int)$parts[0] * 60) + (int)$parts[1];
		}
		if ($count === 1) {
			return (int)$parts[0];
		}
		return 0;
	}

	/**
	 * Format total seconds into a compact, human-readable watch time string.
	 * Formats as 'd h m' (days omitted if 0). Examples: '1d 2h 15m', '2h 15m', '45m', '2m 30s', '35s'.
	 *
	 * @param int $totalSeconds
	 * @return string Formatted watch time or empty string if 0.
	 */
	public static function formatSecondsToWatchTime(int $totalSeconds): string {
		if ($totalSeconds <= 0) {
			return '';
		}

		if ($totalSeconds >= 300) {
			$totalSeconds = ($totalSeconds % 60 >= 30)
				? (intdiv($totalSeconds, 60) + 1) * 60
				: intdiv($totalSeconds, 60) * 60;
		}

		$days = intdiv($totalSeconds, 86400);
		$hours = intdiv($totalSeconds % 86400, 3600);
		$minutes = intdiv($totalSeconds % 3600, 60);
		$seconds = $totalSeconds % 60;

		$parts = [];
		if ($days > 0) {
			$parts[] = $days . 'd';
		}
		if ($hours > 0) {
			$parts[] = $hours . 'h';
		}
		if ($minutes > 0) {
			$parts[] = $minutes . 'm';
		}

		if (!empty($parts)) {
			if ($days === 0 && $hours === 0 && $minutes < 5 && $seconds > 0) {
				$parts[] = $seconds . 's';
			}
			return implode(' ', $parts);
		}

		return $seconds . 's';
	}

	/**
	 * Calculate total watch time in seconds for a list of video IDs using cached durations.
	 *
	 * @param list<string> $vids
	 * @return int Total seconds
	 */
	public static function calculateWatchTimeFromVids(array $vids): int {
		self::initCache();
		$uniqueVids = array_values(array_unique($vids));
		$totalSeconds = 0;

		foreach ($uniqueVids as $vid) {
			$item = self::$cache[$vid] ?? null;
			if (self::hasVideoDetails($item) && is_array($item)) {
				$dur = $item['duration'] ?? null;
				if (is_string($dur)) {
					$totalSeconds += self::durationToSeconds($dur);
				}
			}
		}

		return $totalSeconds;
	}

	/**
	 * Render the total unread YouTube watch time.
	 *
	 * @return string HTML span containing formatted watch time or empty string.
	 */
	public static function renderWatchTime(): string {
		if (!self::isWatchTimeEnabled()) {
			return '';
		}

		if (self::$watchTime !== null) {
			return self::$watchTime;
		}

		if (class_exists('FreshRSS_Context', false) && FreshRSS_Context::$total_unread <= 0) {
			self::$watchTime = '';
			return '';
		}

		if (!class_exists('FreshRSS_Factory', false)) {
			self::$watchTime = '';
			return '';
		}

		$totalUnread = class_exists('FreshRSS_Context', false) ? FreshRSS_Context::$total_unread : 1000;
		$now = time();
		$cacheFile = self::getCacheFile();
		$cacheMtime = is_file($cacheFile) ? (int)(@filemtime($cacheFile) ?: 0) : 0;
		$watchFile = self::getWatchTimeFile();
		$cachedWatch = null;
		if (is_file($watchFile)) {
			$rawWatch = @file_get_contents($watchFile);
			if (is_string($rawWatch) && $rawWatch !== '') {
				$decodedWatch = json_decode($rawWatch, true);
				if (is_array($decodedWatch)) {
					$cachedWatch = $decodedWatch;
				}
			}
		}

		if (
			is_array($cachedWatch)
			&& ($now - self::toInt($cachedWatch['timestamp'] ?? 0)) < self::WATCH_TIME_CACHE_TTL
			&& array_key_exists('unread', $cachedWatch)
			&& self::toInt($cachedWatch['unread']) === $totalUnread
			&& array_key_exists('cache_mtime', $cachedWatch)
			&& self::toInt($cachedWatch['cache_mtime']) === $cacheMtime
		) {
			$totalSeconds = self::toInt($cachedWatch['seconds'] ?? 0);
		} else {
			$maxLimit = self::getWatchTimeLimit();
			$limit = min($maxLimit, max(1, $totalUnread));

			$vids = self::fetchRecentVideoIds($limit, true);
			if (empty($vids)) {
				$totalSeconds = 0;
			} else {
				$totalSeconds = self::calculateWatchTimeFromVids($vids);
			}

			$encodedWatch = json_encode([
				'seconds' => $totalSeconds,
				'unread' => $totalUnread,
				'cache_mtime' => $cacheMtime,
				'timestamp' => $now,
			], JSON_UNESCAPED_SLASHES);
			if (is_string($encodedWatch)) {
				self::writeFileAtomic($watchFile, $encodedWatch);
			}
		}

		$formatted = self::formatSecondsToWatchTime($totalSeconds);
		self::$watchTime = ($formatted === '')
			? ''
			: '<span class="yt-watchtime"> (<span class="yt-watchtime-text">' .
				htmlspecialchars($formatted, ENT_NOQUOTES, 'UTF-8') .
				'</span>)</span>';

		return self::$watchTime;
	}

	/**
	 * Retrieve all user labels attached to a given entry.
	 * Batch-loads all entry-to-label mappings in a single query on first use
	 * to avoid N+1 SQL queries when rendering a page of entries.
	 *
	 * @param FreshRSS_Entry $entry
	 * @return list<string>
	 */
	public static function getEntryLabels(FreshRSS_Entry $entry): array {
		if (!self::isShowEntryLabelsEnabled()) {
			return [];
		}

		$entryId = $entry->id();
		if ($entryId === '') {
			return [];
		}

		if (self::$entryLabels === null) {
			self::$entryLabels = [];
			self::$entryLabelsPreloaded = false;
			self::$hasLabels = null;
		}

		if (self::$hasLabels === null) {
			self::$hasLabels = false;
			if (class_exists('FreshRSS_Context', false) && class_exists('FreshRSS_Factory', false)) {
				try {
					self::$hasLabels = !empty(FreshRSS_Context::labels());
				} catch (\Throwable) {
					self::$hasLabels = false;
				}
			}
		}

		if (!self::$hasLabels) {
			return [];
		}

		$key = 'e_' . $entryId;
		if (self::$entryLabelsPreloaded) {
			return self::$entryLabels[$key] ?? [];
		}

		try {
			$tagDao = FreshRSS_Factory::createTagDao();
			$batchMap = $tagDao->getEntryIdsTagNames([]);
			$normalized = [];
			foreach ($batchMap as $batchKey => $tagNames) {
				$names = [];
				foreach ($tagNames as $tagName) {
					$names[] = self::toStr($tagName);
				}
				if (count($names) > 1) {
					sort($names, SORT_STRING);
				}
				$normalized[(string)$batchKey] = $names;
			}
			self::$entryLabels = $normalized;
			self::$entryLabelsPreloaded = true;
			return self::$entryLabels[$key] ?? [];
		} catch (\Throwable) {
			self::$entryLabels = [];
			self::$entryLabelsPreloaded = true;
			return [];
		}
	}

	/**
	 * Render inline label badges for an article's attached labels.
	 *
	 * @param FreshRSS_Entry $entry
	 * @return string HTML spans or empty string
	 */
	public static function renderEntryLabels(FreshRSS_Entry $entry): string {
		$labels = self::getEntryLabels($entry);

		if (empty($labels)) {
			return '';
		}
		$icon = function_exists('_i') ? _i('label') : '';
		$html = ' <span class="custom-entry-labels">';
		foreach ($labels as $label) {
			$decoded = htmlspecialchars_decode((string)$label, ENT_QUOTES);
			$escaped = htmlspecialchars($decoded, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$html .= '<span class="custom-entry-label" data-label="' . $escaped . '">' . $icon . ' ' . $escaped . '</span>';
		}
		$html .= '</span>';
		return $html;
	}

	/**
	 * Determine whether a FreshRSS entry is a YouTube Short.
	 */
	public static function isYoutubeShort(FreshRSS_Entry $entry): bool {
		$link = $entry->link();
		$guid = $entry->guid();
		if (self::extractVideoId($link) === null && ($guid === $link || self::extractVideoId($guid) === null)) {
			return false;
		}
		if (stripos($link, '/shorts/') !== false || ($guid !== $link && stripos($guid, '/shorts/') !== false)) {
			return true;
		}
		return preg_match('/(?:^|\s)#shorts\b/i', $entry->title()) === 1;
	}

	/**
	 * Normalize a URL for comparison (strips scheme, leading www., and trailing slashes).
	 */
	private static function normalizeUrlForMatch(string $url): string {
		$normalized = mb_strtolower(trim(htmlspecialchars_decode($url, ENT_QUOTES)), 'UTF-8');
		$normalized = preg_replace('#^https?://(?:www\.)?#', '', $normalized) ?? $normalized;
		return rtrim($normalized, '/');
	}

	/**
	 * Check whether a handle (@...) or channel ID (UC...) appears in a URL with proper boundaries.
	 */
	private static function urlContainsIdentifier(string $haystack, string $identifier): bool {
		if ($haystack === '') {
			return false;
		}
		$pattern = '/(?:^|[\/?&=#])' . preg_quote($identifier, '/') . '(?:$|[\/?&#])/i';
		return preg_match($pattern, $haystack) === 1;
	}

	/**
	 * Normalize a configured channels list into typed match entries.
	 *
	 * @param array<int|string, mixed> $channels
	 * @return list<array{type:string,value:int|string}>
	 */
	private static function normalizeChannels(array $channels): array {
		$idRules = [];
		$exactRules = [];
		$urlRules = [];
		$substrRules = [];
		foreach ($channels as $channel) {
			if (is_int($channel)) {
				if ($channel > 0) {
					$idRules[] = ['type' => 'id', 'value' => $channel];
				}
				continue;
			}
			if (!is_string($channel)) {
				continue;
			}
			$needle = mb_strtolower(trim($channel), 'UTF-8');
			if ($needle === '') {
				continue;
			}
			if (ctype_digit($needle)) {
				$idRules[] = ['type' => 'id', 'value' => (int)$needle];
				continue;
			}
			if (str_starts_with($needle, 'http://') || str_starts_with($needle, 'https://')) {
				$urlRules[] = ['type' => 'url', 'value' => self::normalizeUrlForMatch($needle)];
				continue;
			}
			$exactRules[] = ['type' => 'exact', 'value' => $needle];
			if ((str_starts_with($needle, 'uc') && strlen($needle) >= 20) || str_starts_with($needle, '@')) {
				$substrRules[] = ['type' => 'substr', 'value' => $needle];
			}
		}
		return array_merge($idRules, $exactRules, $urlRules, $substrRules);
	}

	/**
	 * Check whether an entry's feed matches any channel entry in the configured list.
	 *
	 * @param FreshRSS_Entry $entry
	 * @param array<int|string, mixed> $channels
	 * @return bool
	 */
	public static function matchesChannel(FreshRSS_Entry $entry, array $channels): bool {
		if (empty($channels)) {
			return false;
		}
		$feed = $entry->feed();
		if ($feed === null) {
			return false;
		}

		$configured = self::getMarkShortsReadChannels();
		if ($channels === $configured) {
			if (self::$normalized_channels === null) {
				self::$normalized_channels = self::normalizeChannels($configured);
			}
			$rules = self::$normalized_channels;
		} else {
			$rules = self::normalizeChannels($channels);
		}

		$feedId = $feed->id();
		$feedName = null;
		$feedNameEscaped = null;
		$feedUrl = null;
		$feedWebsite = null;
		$feedUrlNorm = null;
		$feedWebsiteNorm = null;

		foreach ($rules as $rule) {
			$val = $rule['value'];
			if ($rule['type'] === 'id') {
				if ($val === $feedId) {
					return true;
				}
				continue;
			}
			if ($rule['type'] === 'exact') {
				$feedName ??= mb_strtolower(trim($feed->name(true)), 'UTF-8');
				if ($val === $feedName) {
					return true;
				}
				$feedNameEscaped ??= mb_strtolower(trim($feed->name(false)), 'UTF-8');
				if ($val === $feedNameEscaped) {
					return true;
				}
				$feedUrl ??= mb_strtolower($feed->url(), 'UTF-8');
				if ($val === $feedUrl) {
					return true;
				}
				$feedWebsite ??= mb_strtolower($feed->website(), 'UTF-8');
				if ($val === $feedWebsite) {
					return true;
				}
				continue;
			}
			if ($rule['type'] === 'url' && is_string($val)) {
				$feedUrlNorm ??= self::normalizeUrlForMatch($feed->url());
				if ($feedUrlNorm !== '' && $val === $feedUrlNorm) {
					return true;
				}
				$feedWebsiteNorm ??= self::normalizeUrlForMatch($feed->website());
				if ($feedWebsiteNorm !== '' && $val === $feedWebsiteNorm) {
					return true;
				}
				continue;
			}
			if (is_string($val)) {
				$feedUrl ??= mb_strtolower($feed->url(), 'UTF-8');
				if (self::urlContainsIdentifier($feedUrl, $val)) {
					return true;
				}
				$feedWebsite ??= mb_strtolower($feed->website(), 'UTF-8');
				if (self::urlContainsIdentifier($feedWebsite, $val)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Determine whether a YouTube Short entry should be automatically marked as read.
	 */
	public static function shouldMarkShortAsRead(FreshRSS_Entry $entry): bool {
		$markAll = self::isMarkAllShortsReadEnabled();
		$channels = $markAll ? [] : self::getMarkShortsReadChannels();
		if (!$markAll && empty($channels)) {
			return false;
		}
		if (!self::isYoutubeShort($entry)) {
			return false;
		}
		return $markAll || self::matchesChannel($entry, $channels);
	}
}
