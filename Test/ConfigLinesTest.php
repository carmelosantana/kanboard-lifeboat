<?php
use Kanboard\Plugin\Lifeboat\Core\ConfigLines;
use PHPUnit\Framework\TestCase;

/**
 * The config lines a move prints (spec: Flows → Move, step 5; ruling R41): DB_* in config.php and environment form,
 * never DATABASE_URL (Kanboard 1.2.47 does not read it), and never the password.
 */
class ConfigLinesTest extends TestCase
{
    private const SECRET = 'S3cr3t-pa55w0rd';

    private const PG = ['driver' => 'postgres', 'hostname' => 'db.example.test', 'port' => '5432', 'username' => 'kanboard',
        'password' => self::SECRET, 'database' => 'kanboard'];

    public function testPasswordNeverPrinted(): void
    {
        foreach ([self::PG, ['driver' => 'mysql'] + self::PG, ['ssl_ca' => '/etc/ssl/ca.pem', 'port' => null] + self::PG] as $settings) {
            $lines = ConfigLines::for($settings);
            $all = implode("\n", array_merge($lines['config'], $lines['env']));

            $this->assertStringNotContainsString(self::SECRET, $all, $settings['driver']);
            $this->assertStringNotContainsString('S3cr3t', $all);
            $this->assertContains("define('DB_PASSWORD', '<password>');", $lines['config']);
            $this->assertContains('DB_PASSWORD=<password>', $lines['env']);
        }
        // An empty password is still the placeholder: the line never tells what the password is.
        $this->assertContains('DB_PASSWORD=<password>', ConfigLines::for(['password' => ''] + self::PG)['env']);
    }

    public function testPostgresLines(): void
    {
        $this->assertSame([
            'config' => [
                "define('DB_DRIVER', 'postgres');",
                "define('DB_HOSTNAME', 'db.example.test');",
                "define('DB_PORT', 5432);",
                "define('DB_USERNAME', 'kanboard');",
                "define('DB_PASSWORD', '<password>');",
                "define('DB_NAME', 'kanboard');",
            ],
            'env' => [
                'DB_DRIVER=postgres',
                'DB_HOSTNAME=db.example.test',
                'DB_PORT=5432',
                'DB_USERNAME=kanboard',
                'DB_PASSWORD=<password>',
                'DB_NAME=kanboard',
            ],
        ], ConfigLines::for(self::PG));
    }

    public function testNoDatabaseUrl(): void
    {
        foreach ([self::PG, ['driver' => 'mysql'] + self::PG, ['driver' => 'sqlite', 'filename' => '/srv/kanboard/data/moved.sqlite']] as $settings) {
            $lines = ConfigLines::for($settings);
            $this->assertStringNotContainsString('DATABASE_URL', implode("\n", array_merge($lines['config'], $lines['env'])));
            $this->assertCount(count($lines['config']), $lines['env'], 'the same names in both forms');
        }
    }

    public function testMysqlWithSslAndNoPort(): void
    {
        $lines = ConfigLines::for(['driver' => 'mysql', 'port' => '', 'ssl_key' => '/k.pem', 'ssl_cert' => '/c.pem', 'ssl_ca' => '/ca.pem'] + self::PG);

        $this->assertSame([
            'DB_DRIVER=mysql', 'DB_HOSTNAME=db.example.test', 'DB_USERNAME=kanboard', 'DB_PASSWORD=<password>', 'DB_NAME=kanboard',
            'DB_SSL_KEY=/k.pem', 'DB_SSL_CERT=/c.pem', 'DB_SSL_CA=/ca.pem',
        ], $lines['env']);
        $this->assertContains("define('DB_SSL_CA', '/ca.pem');", $lines['config']);
    }

    public function testSslLinesForMysqlOnly(): void
    {
        // Task 18 review M5: Kanboard's Postgres driver takes no SSL settings, so a DB_SSL_* line would do nothing.
        $ssl = ['ssl_key' => '/k.pem', 'ssl_cert' => '/c.pem', 'ssl_ca' => '/ca.pem'];
        $pg = ConfigLines::for($ssl + self::PG);

        $this->assertStringNotContainsString('DB_SSL', implode("\n", array_merge($pg['config'], $pg['env'])));
        $this->assertContains('DB_SSL_CA=/ca.pem', ConfigLines::for(['driver' => 'mysql'] + $ssl + self::PG)['env']);
    }

    public function testSqliteNamesTheFile(): void
    {
        $this->assertSame([
            'config' => ["define('DB_DRIVER', 'sqlite');", "define('DB_FILENAME', '/srv/kan board/data/moved.sqlite');"],
            'env' => ['DB_DRIVER=sqlite', "DB_FILENAME='/srv/kan board/data/moved.sqlite'"],
        ], ConfigLines::for(['driver' => 'sqlite', 'filename' => '/srv/kan board/data/moved.sqlite', 'password' => self::SECRET]));
    }

    public function testBracketedIpv6IsBareForPostgres(): void
    {
        // Task 3 minor: libpq takes an IPv6 address without brackets.
        $this->assertContains('DB_HOSTNAME=::1', ConfigLines::for(['hostname' => '[::1]'] + self::PG)['env']);
        $this->assertContains("DB_HOSTNAME='[::1]'", ConfigLines::for(['driver' => 'mysql', 'hostname' => '[::1]'] + self::PG)['env'], 'quoted: a shell glob otherwise');
    }

    public function testValuesAreQuotedAsPhp(): void
    {
        $lines = ConfigLines::for(['database' => "it's"] + self::PG);

        $this->assertContains("define('DB_NAME', 'it\\'s');", $lines['config']);
        $this->assertContains("DB_NAME='it'\\''s'", $lines['env']);
    }
}
