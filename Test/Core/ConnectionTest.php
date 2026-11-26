<?php
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Connection on the host (SQLite only here): the options every connection carries, and the settings refused
 * before any connection is tried. MySQL's options are asserted in EngineSmokeTest (the host has no pdo_mysql).
 */
class ConnectionTest extends TestCase
{
    private const OK = ['hostname' => 'db.example.test', 'port' => '5432', 'username' => 'kanboard', 'password' => 'p w=\'x\'', 'database' => 'kanboard'];

    public function testSqliteConnection(): void
    {
        $pdo = Connection::open(['driver' => 'sqlite', 'filename' => ':memory:']);
        $this->assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
        $this->assertSame('sqlite', Connection::driver($pdo));
        $this->assertSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());
    }

    public function testSqlitePathMayHoldSpaces(): void
    {
        $dir = sys_get_temp_dir().'/lb t='.bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            Connection::open(['driver' => 'sqlite', 'filename' => "$dir/a b.sqlite"])->exec('CREATE TABLE t (id INTEGER)');
            $this->assertFileExists("$dir/a b.sqlite");
        } finally {
            @unlink("$dir/a b.sqlite");
            rmdir($dir);
        }
    }

    public function testOptionsTurnExceptionsOn(): void
    {
        foreach (['sqlite', 'postgres'] as $driver) {
            $this->assertSame(PDO::ERRMODE_EXCEPTION, Connection::options($driver)[PDO::ATTR_ERRMODE] ?? null, $driver);
        }
    }

    public function testBracketedIpv6IsBareForPostgresOnly(): void
    {
        // Task 3 minor: libpq takes an IPv6 address without brackets; the check still allows them in.
        $this->assertSame('::1', Connection::bareHost('[::1]'));
        $this->assertSame('fe80::1', Connection::bareHost('[fe80::1]'));
        foreach (['db.example.test', '::1', '10.0.0.1', '[db]x', '[::1'] as $host) {
            $this->assertSame($host, Connection::bareHost($host));
        }
    }

    public function testUnknownDriverIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Connection::open(['driver' => 'mssql', 'database' => 'x']);
    }

    public function testSslSettingsRefusedForPostgres(): void
    {
        // Task 18 review M5: ssl_* apply to MySQL only (as in Kanboard). A Postgres target with them would be reached
        // without TLS, so they are refused before any connection is tried; empty values are no setting at all.
        foreach (['ssl_key', 'ssl_cert', 'ssl_ca'] as $key) {
            try {
                Connection::open(['driver' => 'postgres', $key => '/etc/ssl/x.pem'] + self::OK);
                $this->fail("expected $key to be refused");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('MySQL', $e->getMessage(), $key);
            }
        }
        try {
            Connection::open(['driver' => 'postgres', 'ssl_ca' => '', 'ssl_key' => null] + self::OK);
            $this->fail('expected PDO to refuse: no pdo_pgsql here, or no such host');
        } catch (PDOException $e) {
            // Past the SSL check: PDO refuses (no driver on this host, or db.example.test does not resolve).
            $this->assertStringNotContainsString('MySQL', $e->getMessage());
        }
    }

    /**
     * pdo_pgsql turns `;` into a space and hands the rest to libpq as conninfo, where a space starts a new
     * keyword (sslmode=, options=-c…, passfile=, service=, host lists); MySQL splits on `;`.
     */
    public static function injections(): array
    {
        $cases = [];
        foreach (['postgres', 'mysql'] as $driver) {
            foreach ([
                'database keyword' => ['database' => 'kanboard sslmode=disable'],
                'database semicolon' => ['database' => 'kanboard;sslmode=disable'],
                'database quote' => ['database' => "kanboard'"],
                'database backslash' => ['database' => 'kanboard\\'],
                'database equals' => ['database' => 'sslmode=disable'],
                'database tab' => ['database' => "kanboard\tsslmode=disable"],
                'hostname keyword' => ['hostname' => 'h sslmode=disable'],
                'hostname list' => ['hostname' => 'a,b'],
                'hostname socket' => ['hostname' => 'db;unix_socket=/tmp/x'],
                'hostname path' => ['hostname' => '/var/run/postgresql'],
                'port keyword' => ['port' => '5432 options=x'],
                'port word' => ['port' => 'x'],
                'username keyword' => ['username' => 'kb passfile=/etc/passwd'],
                'username quote' => ['username' => "kb'"],
                'nul' => ['database' => "kanboard\0x"],
            ] as $name => $bad) {
                $cases["$driver $name"] = [['driver' => $driver] + $bad + self::OK];
            }
        }

        return $cases;
    }

    /** @dataProvider injections */
    public function testDsnInjectionIsRefused(array $settings): void
    {
        $this->expectException(InvalidArgumentException::class);
        Connection::open($settings);
    }
}
