<?php
namespace Kanboard\Plugin\Lifeboat\Core;

/**
 * Every failure Lifeboat reports to a person carries one of the frozen codes below. Templates and the CLI map
 * the code to wording; tests assert the code. The context names what failed (table, column, row id), never
 * a path, secret, key or token.
 */
final class LifeboatException extends \RuntimeException
{
    public const CODES = [
        'archive_invalid',
        'decrypt_failed',
        'key_missing',
        'version_mismatch',
        'plugin_version_mismatch',
        'table_unowned',
        'length_exceeded',
        'nul_in_text',
        'invalid_utf8',
        'duplicate_casefold',
        'fk_cycle',
        'verify_failed',
        'lease_held',
        'reauth_required',
        'web_restore_disabled',
        'target_is_source',
        'target_not_empty',
        'disk_space',
        'destination_refused',
        'protocol_unavailable',
        'unencrypted_untrusted',
        'requests_running',
        'target_unreachable',
    ];

    private string $errorCode;
    private array $context;

    public function __construct(string $code, array $context = [], ?\Throwable $previous = null)
    {
        if (!in_array($code, self::CODES, true)) {
            throw new \InvalidArgumentException('Unknown Lifeboat error code');
        }
        parent::__construct($code, 0, $previous);
        $this->errorCode = $code;
        $this->context = $context;
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function context(): array
    {
        return $this->context;
    }
}
