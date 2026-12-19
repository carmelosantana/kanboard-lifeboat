<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Export\ExportResult;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\ArchiveModel;
use Kanboard\Plugin\Lifeboat\Model\RetentionIncomplete;

/** The archive list: rows addressed by id only, paths resolved inside archives/, and retention per kind. */
class ArchiveModelTest extends LifeboatTestCase
{
    private int $clock = 1795000000;

    private function archives(): ArchiveModel
    {
        return $this->container['lifeboatArchives'];
    }

    /** A fake archive file in archives/ and its ExportResult; created_at advances one second per call. */
    private function fake(): ExportResult
    {
        $at = $this->clock++;
        $name = 'lifeboat-'.gmdate('Ymd\THis\Z', $at).'-'.bin2hex(random_bytes(8)).'.zip.lbx';
        $path = $this->container['lifeboatPaths']->archives().'/'.$name;
        file_put_contents($path, 'LBX1 fake');
        $id = bin2hex(random_bytes(16));
        $manifest = new Manifest($id, $at, '1.2.47', 'sqlite', [], [], [], false);

        return new ExportResult($id, $path, 9, hash_file('sha256', $path), $manifest);
    }

    private function add(string $kind): int
    {
        return $this->archives()->register($this->fake(), $kind, 'instance', 1);
    }

    public function testRegisterAndGet(): void
    {
        $r = $this->fake();
        $id = $this->archives()->register($r, 'manual', 'passphrase', 7);
        $row = $this->archives()->get($id);
        $this->assertSame(basename($r->path), $row['filename']);
        $this->assertSame($r->archiveId, $row['archive_id']);
        $this->assertSame('passphrase', $row['key_kind']);
        $this->assertSame(7, (int) $row['created_by']);
        $this->assertSame(1795000000, (int) $row['created_at']);
        $this->assertNull($this->archives()->get($id + 1));
    }

    public function testRegisterRefusesUnknownKindsAndForeignPaths(): void
    {
        foreach ([['weekly', 'instance'], ['manual', 'plain']] as [$kind, $keyKind]) {
            try {
                $this->archives()->register($this->fake(), $kind, $keyKind, null);
                $this->fail("$kind/$keyKind accepted");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $r = $this->fake();
        $outside = new ExportResult($r->archiveId, $this->base.'/'.basename($r->path), 9, $r->sha256, $r->manifest);
        $this->expectException(\InvalidArgumentException::class);
        $this->archives()->register($outside, 'manual', 'instance', null);
    }

    public function testAllIsNewestFirst(): void
    {
        $a = $this->add('manual');
        $b = $this->add('safety');
        $c = $this->add('import');
        $this->assertSame([$c, $b, $a], array_map(fn ($r) => (int) $r['id'], $this->archives()->all()));
    }

    public function testPathOfResolvesInsideArchives(): void
    {
        $id = $this->add('manual');
        $path = $this->archives()->pathOf($id);
        $this->assertSame(realpath($this->root.'/archives').'/'.$this->archives()->get($id)['filename'], $path);
    }

    public function testPathOfRefusesSymlinkEscape(): void
    {
        $id = $this->add('manual');
        $name = $this->archives()->get($id)['filename'];
        $inside = $this->root.'/archives/'.$name;
        unlink($inside);
        file_put_contents($this->base.'/secret', 'not an archive');
        symlink($this->base.'/secret', $inside);

        $this->assertRefused($id);

        // A symlink to another file inside archives/ is refused too: the row's own entry must be the file.
        unlink($inside);
        $other = $this->root.'/archives/lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx';
        file_put_contents($other, 'LBX1 another archive');
        symlink($other, $inside);
        $this->assertRefused($id);

        // The same row with a regular file in its place resolves again.
        unlink($inside);
        file_put_contents($inside, 'LBX1');
        $this->assertSame(realpath($inside), $this->archives()->pathOf($id));
    }

    public function testPathOfRefusesTamperedFilenameAndMissingFile(): void
    {
        $id = $this->add('manual');
        $db = $this->container['db'];
        foreach (['../lifeboat/key', '/etc/passwd', 'lifeboat-x.zip.lbx', "lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx\n"] as $bad) {
            $db->table('lifeboat_archives')->eq('id', $id)->update(['filename' => $bad]);
            $this->assertRefused($id);
        }
        $db->table('lifeboat_archives')->eq('id', $id)->update(['filename' => 'lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx']);
        $this->assertRefused($id); // well-formed but no such file
        $this->assertRefused($id + 99); // no such row
    }

    private function assertRefused(int $id): void
    {
        try {
            $this->archives()->pathOf($id);
            $this->fail('pathOf accepted archive '.$id);
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
        }
    }

    public function testDeleteRemovesFileAndRow(): void
    {
        $id = $this->add('manual');
        $path = $this->archives()->pathOf($id);
        $this->archives()->delete($id);
        $this->assertNull($this->archives()->get($id));
        $this->assertFileDoesNotExist($path);
    }

    public function testDeleteKeepsTheRowWhenTheFileCannotBeRemoved(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores directory permissions');
        }
        $id = $this->add('manual');
        $path = $this->archives()->pathOf($id);
        chmod($this->root.'/archives', 0500);
        try {
            $this->archives()->delete($id);
            $this->fail('delete reported success');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('/', $e->getMessage(), 'no path in the message');
        } finally {
            chmod($this->root.'/archives', 0700);
        }
        $this->assertNotNull($this->archives()->get($id));
        $this->assertFileExists($path);
    }

    public function testDeleteDropsTheRowOfAMalformedFilename(): void
    {
        $id = $this->add('manual');
        $this->container['db']->table('lifeboat_archives')->eq('id', $id)->update(['filename' => '../key']);
        $this->archives()->delete($id);
        $this->assertNull($this->archives()->get($id));
    }

    public function testDeleteRemovesASymlinkNotItsTarget(): void
    {
        $id = $this->add('manual');
        $inside = $this->root.'/archives/'.$this->archives()->get($id)['filename'];
        unlink($inside);
        file_put_contents($this->base.'/secret', 'keep me');
        symlink($this->base.'/secret', $inside);
        $this->archives()->delete($id);
        $this->assertFalse(is_link($inside));
        $this->assertFileExists($this->base.'/secret');
    }

    public function testRetentionPoolsManualAndScheduledAndKeepsThreeSafety(): void
    {
        $manual = [];
        $safety = [];
        for ($i = 0; $i < 4; $i++) {
            $manual[] = $this->add($i % 2 ? 'scheduled' : 'manual');
            $safety[] = $this->add('safety');
        }
        $import = $this->add('import');

        $deleted = $this->archives()->applyRetention(2);

        sort($deleted);
        $expected = [$manual[0], $manual[1], $safety[0]];
        sort($expected);
        $this->assertSame($expected, $deleted);
        $left = array_map(fn ($r) => (int) $r['id'], $this->archives()->all());
        $this->assertSame([$import, $safety[3], $manual[3], $safety[2], $manual[2], $safety[1]], $left);
        $this->assertCount(6, self::names($this->root.'/archives'));
    }

    public function testRetentionNeverDeletesTheExceptedArchive(): void
    {
        $old = $this->add('manual');
        $this->clock -= 10; // the new archive's created_at is older than an existing one (clock skew)
        $new = $this->add('manual');
        $this->assertSame([$old], $this->archives()->applyRetention(1, $new));
        $this->assertSame([$new], array_map(fn ($r) => (int) $r['id'], $this->archives()->all()));
    }

    public function testRetentionGoesPastAnUndeletableArchive(): void
    {
        // Kills: one undeletable file stopping the loop, so older archives and the safety pool are never trimmed.
        $model = new class ($this->container) extends ArchiveModel {
            public array $stuck = [];

            public function delete(int $id): void
            {
                if (in_array($id, $this->stuck, true)) {
                    throw new \RuntimeException('Cannot remove the archive file');
                }
                parent::delete($id);
            }
        };
        unset($this->container['lifeboatArchives']);
        $this->container['lifeboatArchives'] = $model;
        $m0 = $this->add('manual');
        $m1 = $this->add('manual');
        $m2 = $this->add('manual');
        $s = [];
        for ($i = 0; $i < 4; $i++) {
            $s[] = $this->add('safety');
        }
        $model->stuck = [$m1]; // newest candidate first: the undeletable one is ahead of the deletable $m0

        try {
            $model->applyRetention(1);
            $this->fail('a retention that left an archive behind reported success');
        } catch (RetentionIncomplete $e) {
            $this->assertSame([$m0, $s[0]], $e->deleted);
            $this->assertSame([$m1], $e->failed);
            $this->assertStringNotContainsString('/', $e->getMessage());
            $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }
        $left = array_map(fn ($r) => (int) $r['id'], $model->all());
        $this->assertSame([$s[3], $s[2], $s[1], $m2, $m1], $left);
    }

    public function testRetentionBelowOneKeepsOne(): void
    {
        $this->add('manual');
        $b = $this->add('manual');
        $this->archives()->applyRetention(0);
        $this->assertSame([$b], array_map(fn ($r) => (int) $r['id'], $this->archives()->all()));
    }

    public function testNameRegexMatchesTheArchiveName(): void
    {
        $this->assertMatchesRegularExpression(ArchiveModel::NAME_REGEX, 'lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx');
        foreach (['lifeboat-20261124T120000Z-0123456789ABCDEF.zip.lbx', 'lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx.part', 'x/lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx'] as $bad) {
            $this->assertDoesNotMatchRegularExpression(ArchiveModel::NAME_REGEX, $bad);
        }
    }

    // Kills: agent backups sharing the manual pool (ten of them would retire every backup a person made).
    public function testAgentBackupsHaveTheirOwnPoolOfThree(): void
    {
        $manual = [$this->add('manual'), $this->add('manual')];
        $safety = $this->add('safety');
        $agent = [];
        for ($i = 0; $i < 10; $i++) {
            $agent[] = $this->add('agent');
            $this->archives()->applyRetention(5, end($agent));
        }
        $left = array_map(fn ($r) => (int) $r['id'], $this->archives()->all());
        $this->assertSame([$agent[9], $agent[8], $agent[7], $safety, $manual[1], $manual[0]], $left);
    }

    // Kills: an off-by-one in the page, an unstable order between pages, or a page that reads every row.
    public function testPageIsBoundedAndNewestFirst(): void
    {
        $ids = [$this->add('manual'), $this->add('agent'), $this->add('safety')];
        $page = fn (int $limit, int $offset): array => array_map(fn ($r) => (int) $r['id'], $this->archives()->page($limit, $offset));
        $this->assertSame([$ids[2], $ids[1]], $page(2, 0));
        $this->assertSame([$ids[0]], $page(2, 2));
        $this->assertSame([], $page(2, 3));
    }

    // Kills: a total that leaves a kind out, sizes counted as rows, or a missing file that is not reported.
    public function testSummaryCountsRowsBytesAndMissingFiles(): void
    {
        $this->assertSame(['count' => 0, 'bytes' => 0, 'kinds' => [], 'passphrase' => 0, 'with_attachments' => 0, 'missing_files' => 0], $this->archives()->summary());
        $this->add('manual');
        $gone = $this->add('manual');
        $this->add('agent');
        $this->archives()->register($this->fake(), 'manual', 'passphrase', null);
        unlink($this->archives()->pathOf($gone));
        $summary = $this->archives()->summary();
        ksort($summary['kinds']);
        $this->assertSame(['count' => 4, 'bytes' => 36, 'kinds' => ['agent' => 1, 'manual' => 3], 'passphrase' => 1, 'with_attachments' => 0, 'missing_files' => 1], $summary);
    }

    // Kills: a presence check that follows a symlink out of archives/, or one that creates the directory.
    public function testPresentFollowsNoLinkAndCreatesNothing(): void
    {
        $id = $this->add('manual');
        $row = $this->archives()->get($id);
        $this->assertTrue($this->archives()->present($row));
        $path = $this->archives()->pathOf($id);
        rename($path, $this->base.'/elsewhere');
        symlink($this->base.'/elsewhere', $path);
        $this->assertFalse($this->archives()->present($row));
        self::rmTree($this->root);
        $this->assertFalse($this->archives()->present($row));
        $this->assertFileDoesNotExist($this->root);
    }
}
