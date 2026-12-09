<?php
require_once __DIR__.'/support/LifeboatControllerCase.php';

use Kanboard\Core\Http\Request;
use Kanboard\Helper\LayoutHelper;

class SettingsContractTest extends LifeboatControllerCase
{
    private const CONTENT = '#config-section .sidebar-content';

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['helper']->register('layout', LayoutHelper::class);
        $this->container['lifeboatEnv']->data = $this->base;
        $this->container['lifeboatEnv']->pluginList = [];
    }

    public function testBackupsRendersTheSettingsContract(): void
    {
        // The URL first: a backup now asks the exposure check, and the config read is cached for the request.
        $this->container['configModel']->save(['application_url' => 'https://kanboard.example.test']);
        $id = $this->backup();
        [, , $html] = $this->ui('backups');

        $this->assertToolPage($html);
        $page = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-slot="settings-page"]');
        $this->assertNotNull($page->querySelector('[data-kind="action"] #lifeboat-check-now'));
        $this->assertNotNull($page->querySelector('[data-kind="secret"][data-width="lg"] [data-slot="secret"] input[name="passphrase"]'));
        $record = $page->querySelector('[data-tone="danger"] [data-slot="record-list"] > [data-part="record"]');
        $this->assertNotNull($record);
        $this->assertNotNull($record->querySelector('[data-part="actions"] a[href*="action=download"]'));
        $this->assertNotNull($record->querySelector('[data-part="actions"] a.js-modal-confirm[href*="action=confirmDelete"][href$="id='.$id.'"]'));
    }

    public function testRestoreRendersTheSettingsContract(): void
    {
        $id = $this->backup(false, 'portable pass');
        [, , $html] = $this->ui('restore');
        $this->assertToolPage($html);

        [, , $html] = $this->ui('preflight', [], [
            'csrf_token' => $this->csrf(), 'source' => 'a'.$id, 'passphrase' => 'portable pass',
        ]);
        $this->assertToolPage($html);
        $this->assertStringContainsString('data-slot="typed-confirm"', $html);
        $this->assertStringNotContainsString('portable pass', $html);
    }

    public function testMoveRendersTheSettingsContract(): void
    {
        [, , $html] = $this->ui('move');
        $this->assertToolPage($html);
        [, , $html] = $this->ui('moveCheck', [], [
            'csrf_token' => $this->csrf(), 'driver' => 'sqlite', 'filename' => 'lifeboat-target.sqlite',
        ]);
        $this->assertToolPage($html);
        $this->assertStringContainsString('lifeboat-target.sqlite', $html);
        $this->assertStringContainsString('name="lease"', $html);
    }

    public function testKeyRendersTheSettingsContract(): void
    {
        [, , $html] = $this->ui('key');
        $this->assertToolPage($html);
        $this->assertStringContainsString('name="secret"', $html);
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        foreach (['backups', 'restore', 'move', 'key', 'preflight', 'moveCheck'] as $action) {
            $this->assertSame(['settings'], $this->modules('LifeboatController', $action, 'Lifeboat'));
        }
        $this->assertSame([], $this->modules('LifeboatStatusController', 'status', 'Lifeboat'));
        $this->assertSame([], $this->modules('DashboardController', 'show', ''));
        $this->assertSame([], $this->modules('LifeboatController', 'backups', 'Other'));
    }

    private function modules(string $controller, string $action, string $plugin): array
    {
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], [
            'controller' => $controller, 'action' => $action, 'plugin' => $plugin,
        ], [], [], []);
        $router = $this->container['router'];
        $router->dispatch();
        $requested = [];
        $this->container['hook']->merge('kit:modules', $requested, [$router->getController(), $router->getPlugin() ?: null]);

        return $requested;
    }

    private function assertToolPage(string $html): void
    {
        $this->assertSettingsContract($html, 'split', self::CONTENT, false);
        $content = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector(self::CONTENT);
        foreach ($content->querySelectorAll('form') as $form) {
            $this->assertNotNull($form->closest('section[data-slot="settings-section"][data-own-actions]'));
            foreach ($form->querySelectorAll('input:not([type="hidden"]), select, button[id]') as $control) {
                $id = $control->getAttribute('id');
                $this->assertNotEmpty($id, $control->getAttribute('name') ?? $control->tagName);
                $row = $control->closest('[data-slot="setting"]');
                $this->assertNotNull($row, $id);
                $this->assertNotNull($row->querySelector('label[for="'.$id.'"]'), $id);
                $this->assertContains($row->getAttribute('data-width'), ['xs', 'sm', 'md', 'lg', 'full'], $id);
            }
        }
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector, bool $stores = true): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        if ($stores) {
            $this->assertCount(1, $forms);
            $form = $forms->item(0);
            $this->assertTrue($page->contains($form));
            $this->assertCount(1, $bars);
            $bar = $bars->item(0);
            $this->assertTrue($form->contains($bar));
            $this->assertTrue($bar->classList->contains('form-actions'));
            $submit = $bar->querySelector('button[type="submit"]');
            $this->assertNotNull($submit);
            $this->assertSame('Save', trim($submit->textContent));
        } else {
            $this->assertCount(0, $forms);
            $this->assertCount(0, $bars);
        }

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
