<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use PDO;

/**
 * Ends every session after a restore (spec: Flows → Restore, step 7; Decision 14).
 *
 * 1. The restoring request's own PHP session is destroyed (session_destroy() removes its row through Kanboard's
 *    database session handler) and its cookie expired when headers can still be sent. Without this, PHP writes
 *    the session back at shutdown and re-inserts it, with its pre-restore user and role.
 * 2. session.save_handler goes back to `files`, so a session started later in this request never reaches the
 *    database either. PHP refuses that ini change once headers are sent; step 1 is what guarantees the purge.
 * 3. The `sessions`, `remember_me`, `password_reset` and `invites` rows are deleted (tables the target lacks are
 *    skipped). Everyone, the restoring admin included, then logs in with the archive's credentials.
 *
 * It runs after the copy committed, never inside its transaction.
 */
final class SessionPurge
{
    public const TABLES = ['sessions', 'remember_me', 'password_reset', 'invites'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function run(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $name = session_name();
            $_SESSION = [];
            // Kanboard's handler reports a failed destroy when the row was never written; the session ends anyway,
            // and every row goes below.
            @session_destroy();
            if (!headers_sent() && ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie((string) $name, '', [
                    'expires' => 1,
                    'path' => $p['path'],
                    'domain' => $p['domain'],
                    'secure' => $p['secure'],
                    'httponly' => $p['httponly'],
                    'samesite' => $p['samesite'] ?: 'Lax',
                ]);
            }
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @ini_set('session.save_handler', 'files');
        }

        $present = array_flip((new Introspector($this->pdo))->tables());
        foreach (self::TABLES as $table) {
            if (isset($present[$table])) {
                $this->pdo->exec('DELETE FROM '.Connection::quoteIdentifier(Connection::driver($this->pdo), $table));
            }
        }
    }
}
