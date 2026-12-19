<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Header;

/**
 * Container key `lifeboatExposure` (spec: Security rules → Archive storage; ruling R31): asks the web server,
 * anonymously, for the newest archive at <application_url>/data/lifeboat/archives/<filename>.
 *
 * probe() answers one of three states: SERVED (HTTP 200 whose body starts with the archive magic LBX1: DATA_DIR is
 * served, the Backups tab warns in red and the restore pre-flight shows a files_in_webroot warning, ruling R4),
 * NOT_SERVED (any other HTTP answer, a catch-all rewrite's 200 login page included) or UNKNOWN (no HTTP answer at
 * all: a connect, DNS or TLS failure, or a URL that is not http(s)). curl only: no cookies, no redirects,
 * http/https only, 5 s for the whole request, the body never read past its first four bytes.
 *
 * status() caches the answer in lifeboat_settings (`exposure`) for TTL seconds, keyed on the newest archive's
 * filename and the application URL, so a new backup is checked again; status(true) ("Check now") always asks.
 * With no archive, or no http(s) application_url, there is nothing to check: NONE, and nothing is requested.
 */
class ExposureCheck extends Base
{
    public const TIMEOUT = 5;
    public const TTL = 3600;
    public const SERVED = 'served';
    public const NOT_SERVED = 'not_served';
    public const UNKNOWN = 'unknown';
    public const NONE = 'none';

    /** @return array{state: string, checked_at: ?int} */
    public function status(bool $force = false): array
    {
        $subject = $this->subject();
        if ($subject === null) {
            return ['state' => self::NONE, 'checked_at' => null];
        }
        [$url, $newest, $key] = $subject;
        $cached = $this->stored($key);
        if (!$force && $cached !== null && $cached['checked_at'] > time() - self::TTL) {
            return $cached;
        }

        $state = $this->probe($url, $newest);
        $now = time();
        try {
            $this->settings()->set(SettingsModel::EXPOSURE, json_encode(['key' => $key, 'state' => $state, 'checked_at' => $now]));
        } catch (\Throwable) {
            // An uncached answer is still an answer.
        }

        return ['state' => $state, 'checked_at' => $now];
    }

    /**
     * The last answer about the newest archive, however old (UNKNOWN when there is none): asks nothing, stores nothing.
     *
     * @return array{state: string, checked_at: ?int}
     */
    public function cached(): array
    {
        $subject = $this->subject();
        if ($subject === null) {
            return ['state' => self::NONE, 'checked_at' => null];
        }

        return $this->stored($subject[2]) ?? ['state' => self::UNKNOWN, 'checked_at' => null];
    }

    /** @return ?array{0: string, 1: string, 2: string} the application URL, the newest archive's name, the cache key */
    private function subject(): ?array
    {
        $url = self::base((string) $this->configModel->get('application_url'));
        $newest = $this->container['lifeboatArchives']->page(1)[0]['filename'] ?? null;
        if ($url === null || !is_string($newest) || !preg_match(ArchiveModel::NAME_REGEX, $newest)) {
            return null;
        }

        return [$url, $newest, hash('sha256', $url."\n".$newest)];
    }

    /** @return ?array{state: string, checked_at: int} the stored answer for $key */
    private function stored(string $key): ?array
    {
        $cached = json_decode($this->settings()->get(SettingsModel::EXPOSURE, '{}'), true);
        if (!is_array($cached) || ($cached['key'] ?? null) !== $key
            || !in_array($cached['state'] ?? null, [self::SERVED, self::NOT_SERVED, self::UNKNOWN], true)) {
            return null;
        }

        return ['state' => $cached['state'], 'checked_at' => (int) ($cached['checked_at'] ?? 0)];
    }

    public function probe(string $applicationUrl, string $filename): string
    {
        $base = self::base($applicationUrl);
        if ($base === null || !$this->curlAvailable() || !preg_match(ArchiveModel::NAME_REGEX, $filename)) {
            return self::UNKNOWN;
        }
        $head = '';
        $ch = curl_init($base.'/data/lifeboat/archives/'.rawurlencode($filename));
        if ($ch === false) {
            return self::UNKNOWN;
        }
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_HEADER => false,
            CURLOPT_USERAGENT => 'Lifeboat exposure check',
            // The status and the first four body bytes are all we need: then stop (curl reports a write error).
            CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$head): int {
                $head .= substr($data, 0, 4 - strlen($head));

                return strlen($head) < 4 ? strlen($data) : 0;
            },
        ]);
        $ok = curl_exec($ch) !== false || curl_errno($ch) === CURLE_WRITE_ERROR;
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch); // curl_close() is deprecated in PHP 8.5; dropping the handle frees it.
        if (!$ok || $status === 0) {
            return self::UNKNOWN;
        }

        return $status === 200 && $head === Header::MAGIC ? self::SERVED : self::NOT_SERVED;
    }

    /** False when PHP has no curl extension: then nothing can be checked (UNKNOWN), and the Backups tab says why. */
    public function curlAvailable(): bool
    {
        return function_exists('curl_init');
    }

    /** The application URL without its trailing slash, or null when it is not an http(s) URL. */
    private static function base(string $url): ?string
    {
        $base = rtrim(trim($url), '/');
        $scheme = strtolower((string) parse_url($base, PHP_URL_SCHEME));

        return $base !== '' && in_array($scheme, ['http', 'https'], true) ? $base : null;
    }

    private function settings(): SettingsModel
    {
        return $this->container['lifeboatSettings'];
    }
}
