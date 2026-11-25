<?php
require_once __DIR__.'/support/LifeboatControllerCase.php';

/**
 * Downloads (spec: Security rules → Downloads): by archive id only, admin and token re-checked, a fixed content
 * type, no caching, an attachment disposition, the bytes streamed from the canonical file.
 */
class DownloadTest extends LifeboatControllerCase
{
    private function download(array $get): array
    {
        return $this->ui('download', $get + ['csrf_token' => $this->reusableCsrf()]);
    }

    public function testHeaders(): void
    {
        $id = $this->backup();
        $row = $this->container['lifeboatArchives']->get($id);
        $path = $this->container['lifeboatArchives']->pathOf($id);

        [$status, $response, $out] = $this->download(['id' => (string) $id]);

        $this->assertSame(200, $status);
        $headers = $response->headers();
        $this->assertSame('no-store', $headers['Cache-Control']);
        $this->assertSame('attachment; filename="'.$row['filename'].'"', $headers['Content-Disposition']);
        $this->assertSame('application/octet-stream', $headers['Content-Type']);
        $this->assertSame((string) filesize($path), $headers['Content-Length']);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame(1, $response->sends, 'headers sent once, before the bytes');
        $this->assertSame(hash_file('sha256', $path), hash('sha256', $out), 'the archive bytes, streamed');
        $rows = $this->logRows();
        $last = end($rows);
        $this->assertSame(['download', 'ok', ['archive' => $id]], [$last['action'], $last['outcome'], json_decode($last['detail'], true)]);
        $this->assertContains([\Psr\Log\LogLevel::INFO, 'Lifeboat: download ok'], $this->log->lines, 'a download reaches the system log');
    }

    public function testUnknownIdIs404(): void
    {
        $this->backup();
        foreach (['999', '0', '-1', 'abc', '1.5', ''] as $id) {
            [$status, , $out] = $this->download(['id' => $id]);
            $this->assertSame(404, $status, "id '$id'");
            $this->assertSame('Not found', $out, "id '$id'");
        }
    }

    public function testNoPathParameterAccepted(): void
    {
        $id = $this->backup();
        [$status, , $out] = $this->download(['file' => '../config.php']);
        $this->assertSame(404, $status, '?file= alone is ignored');
        $this->assertSame('Not found', $out);

        // With a real id, ?file= is still ignored: the archive is what comes back.
        [$status, $response] = $this->download(['id' => (string) $id, 'file' => '../config.php']);
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('attachment; filename="lifeboat-', $response->headers()['Content-Disposition']);
    }

    public function testSymlinkedArchiveIs404(): void
    {
        $id = $this->backup();
        $path = $this->container['lifeboatArchives']->pathOf($id);
        $outside = $this->base.'/outside.bin';
        file_put_contents($outside, 'not an archive');
        unlink($path);
        symlink($outside, $path);

        [$status, , $out] = $this->download(['id' => (string) $id]);
        $this->assertSame(404, $status);
        $this->assertStringNotContainsString('not an archive', $out);
    }
}
