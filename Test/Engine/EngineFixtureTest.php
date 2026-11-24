<?php
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use PHPUnit\Framework\TestCase;

/**
 * The fixture itself, on the host (no engine needed).
 */
class EngineFixtureTest extends TestCase
{
    public function testDropAllContinuesPastAFailureAndRethrows(): void
    {
        $created = new ReflectionProperty(EngineFixture::class, 'created');
        $file = tempnam(sys_get_temp_dir(), 'lb_t_');
        $saved = getenv('LIFEBOAT_TEST_PGSQL');
        putenv('LIFEBOAT_TEST_PGSQL');
        // The Postgres drop fails (no admin URL), the SQLite file after it is still removed.
        $created->setValue(null, [['postgres', 'lb_t_unreachable'], ['sqlite', $file]]);
        try {
            EngineFixture::dropAll();
            $this->fail('dropAll() swallowed the failed drop');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lb_t_unreachable', $e->getMessage());
        } finally {
            if ($saved !== false) {
                putenv('LIFEBOAT_TEST_PGSQL='.$saved);
            }
        }
        $this->assertFileDoesNotExist($file);
        $this->assertSame([], $created->getValue());
    }
}
