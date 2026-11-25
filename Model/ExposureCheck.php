<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;

/**
 * Container key `lifeboatExposure` (spec: Security rules → Archive storage): asks the web server, anonymously,
 * for the newest archive at <application_url>/data/lifeboat/archives/<filename>. A 200 means DATA_DIR is served
 * over HTTP; the Backups tab warns in red and the restore pre-flight's files_in_webroot check uses it (ruling R4).
 *
 * curl only: no cookies, no redirects, http/https only, 5 s for the whole request, the body never read past
 * its first bytes. With no archive, no application_url or a URL that is not http(s), nothing is requested and
 * the answer is false.
 */
class ExposureCheck extends Base
{
    public const TIMEOUT = 5;

    public function run(string $applicationUrl): bool
    {
        $base = rtrim(trim($applicationUrl), '/');
        $scheme = strtolower((string) parse_url($base, PHP_URL_SCHEME));
        if ($base === '' || !in_array($scheme, ['http', 'https'], true) || !function_exists('curl_init')) {
            return false;
        }
        $newest = $this->container['lifeboatArchives']->all()[0]['filename'] ?? null;
        if (!is_string($newest) || !preg_match(ArchiveModel::NAME_REGEX, $newest)) {
            return false;
        }

        $ch = curl_init($base.'/data/lifeboat/archives/'.rawurlencode($newest));
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_HEADER => false,
            CURLOPT_USERAGENT => 'Lifeboat exposure check',
            // The status is all we need: stop at the first body bytes (curl then reports a write error).
            CURLOPT_WRITEFUNCTION => static fn ($ch, string $data): int => 0,
        ]);
        $ok = curl_exec($ch) !== false || curl_errno($ch) === CURLE_WRITE_ERROR;
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return $ok && $status === 200;
    }
}
