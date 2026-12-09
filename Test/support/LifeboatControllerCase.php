<?php
// Shared setup for the controller tests: a recording response (no header() calls), a body-only config layout,
// an admin and a non-admin user with known passwords, and a helper that runs one action the way Kanboard's
// Runner would (AccessForbiddenException is a 403, PageNotFoundException a 404).

require_once __DIR__.'/LifeboatTestCase.php';

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\Lifeboat\Controller\LifeboatController;
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Model\ExposureCheck;
use Kanboard\Plugin\Lifeboat\Model\Lease;

/** Records what would be sent instead of calling header(); the body is echoed, as Response::send() does. */
class LifeboatRecordingResponse extends Response
{
    public int $sends = 0;

    public function send()
    {
        $this->sends++;
        (new \ReflectionProperty(Response::class, 'responseSent'))->setValue($this, true);
        echo $this->body();
    }

    private function prop(string $name): mixed
    {
        return (new \ReflectionProperty(Response::class, $name))->getValue($this);
    }

    public function headers(): array
    {
        return $this->prop('httpHeaders');
    }

    public function code(): int
    {
        return $this->prop('httpStatusCode');
    }

    public function body(): string
    {
        return (string) $this->prop('httpBody');
    }
}

class LifeboatBodyOnlyLayoutHelper extends \Kanboard\Helper\LayoutHelper
{
    public function config($template, array $params)
    {
        return $this->template->render($template, $params);
    }
}

/** ExposureCheck whose probe answers a fixed state, with no network; status() and its cache are the real ones. */
class LifeboatStubExposure extends ExposureCheck
{
    public string $state = ExposureCheck::NOT_SERVED;
    /** @var list<array{0: string, 1: string}> url, filename per probe */
    public array $probes = [];

    public bool $curl = true;

    public function curlAvailable(): bool
    {
        return $this->curl;
    }

    public function probe(string $applicationUrl, string $filename): string
    {
        if (!$this->curlAvailable()) {
            return parent::probe($applicationUrl, $filename);
        }
        $this->probes[] = [$applicationUrl, $filename];

        return $this->state;
    }
}

/**
 * LifeboatController with its process seams replaced: whether the response can be finished early, the
 * end-of-response call (recorded with whatever the test wants to observe at that moment) and the uploaded-file
 * check (true for files the test marks).
 */
class LifeboatTestController extends LifeboatController
{
    /** @var list<mixed> */
    public static array $finished = [];
    /** @var ?\Closure(): mixed */
    public static ?\Closure $onFinish = null;
    /** @var array<string, true> */
    public static array $uploaded = [];
    public static bool $canFinishEarly = true;
    public static int $closedSessions = 0;

    protected function canFinishEarly(): bool
    {
        return self::$canFinishEarly;
    }

    protected function finishResponse(): void
    {
        self::$finished[] = self::$onFinish !== null ? (self::$onFinish)() : true;
    }

    protected function closeSession(): void
    {
        self::$closedSessions++;
    }

    protected function isUploadedFile(string $path): bool
    {
        return isset(self::$uploaded[$path]);
    }
}

abstract class LifeboatControllerCase extends LifeboatTestCase
{
    protected const PASSWORD = 'correct horse battery';
    protected int $adminId;
    protected int $userId;
    protected LifeboatStubExposure $exposure;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        $this->container['helper']->register('layout', LifeboatBodyOnlyLayoutHelper::class);
        $this->exposure = new LifeboatStubExposure($this->container);
        unset($this->container['lifeboatExposure']);
        $this->container['lifeboatExposure'] = $this->exposure;
        $this->adminId = (int) $this->container['userModel']->create(['username' => 'lb-admin', 'password' => self::PASSWORD, 'role' => 'app-admin']);
        $this->userId = (int) $this->container['userModel']->create(['username' => 'lb-user', 'password' => self::PASSWORD, 'role' => 'app-user']);
        LifeboatTestController::$finished = [];
        LifeboatTestController::$onFinish = null;
        LifeboatTestController::$uploaded = [];
        LifeboatTestController::$canFinishEarly = true;
        LifeboatTestController::$closedSessions = 0;
        $this->loginAs($this->adminId);
    }

    protected function tearDown(): void
    {
        Lease::disown();
        $_SESSION = [];
        parent::tearDown();
    }

    protected function loginAs(int $userId): void
    {
        $_SESSION = [];
        $this->container['userSession']->initialize($this->container['userModel']->getById($userId));
        $this->container['memoryCache']->flush();
    }

    /** The instance key as the key page shows it (creates it when missing, as the page would). */
    protected function instanceKeyHex(): string
    {
        return (new KeyStore($this->root, null))->display();
    }

    protected function csrf(): string
    {
        return $this->container['token']->getCSRFToken();
    }

    protected function reusableCsrf(): string
    {
        return $this->container['token']->getReusableCSRFToken();
    }

    /**
     * Runs $action on a fresh controller and answers [status, response, output]. $post === null is a GET.
     *
     * @return array{0: int, 1: LifeboatRecordingResponse, 2: string}
     */
    protected function call(string $class, string $action, array $get = [], ?array $post = null, array $files = [], array $server = []): array
    {
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new Request($this->container, $server + [
            'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REQUEST_URI' => '/index.php',
        ], $get + ['plugin' => 'Lifeboat'], $post ?? [], $files, []);
        $response = new LifeboatRecordingResponse($this->container);
        $this->container['response'] = $response;
        /** @var BaseController $controller */
        $controller = new $class($this->container);
        ob_start();
        try {
            $controller->{$action}();
            $status = $response->code();
        } catch (AccessForbiddenException) {
            $status = 403;
        } catch (PageNotFoundException) {
            $status = 404;
        } finally {
            $out = (string) ob_get_clean();
        }

        return [$status, $response, $out];
    }

    /** @return array{0: int, 1: LifeboatRecordingResponse, 2: string} */
    protected function ui(string $action, array $get = [], ?array $post = null, array $files = [], array $server = []): array
    {
        return $this->call(LifeboatTestController::class, $action, $get, $post, $files, $server);
    }

    protected function flash(): array
    {
        return session_exists('flash') ? (array) session_get('flash') : [];
    }

    protected function backup(bool $files = false, ?string $passphrase = null): int
    {
        return $this->container['lifeboatBackup']->create($files, $passphrase, 'manual', $this->adminId);
    }

    /** Every regular file under the Lifeboat root, recursively. */
    protected function filesUnderRoot(): array
    {
        if (!is_dir($this->root)) {
            return [];
        }
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile()) {
                $out[] = $file->getPathname();
            }
        }

        return $out;
    }
}
