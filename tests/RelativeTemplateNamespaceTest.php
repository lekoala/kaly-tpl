<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests;

use Kaly\Tpl\ViewEngine;
use Kaly\Tpl\ViewException;
use PHPUnit\Framework\TestCase;

final class RelativeTemplateNamespaceTest extends TestCase
{
    use TemporaryViews;

    public function testLayoutAndIncludesResolveInTheCallingTemplateNamespace(): void
    {
        $engine = $this->engine([
            'layout.phtml' => 'app-layout[<?= $v->content() ?>]',
            'post.phtml' => 'app-post',
            'header.phtml' => 'app-header',
        ], [
            'index.phtml' => "<?php \$v->layout('layout'); ?>blog-index:<?= \$v->inc('post') ?>",
            'post.phtml' => "blog-post:<?= \$v->inc('header') ?>",
            'header.phtml' => 'blog-header',
            'layout.phtml' => "blog-layout<?= \$v->inc('header') ?>[<?= \$v->content() ?>]",
        ]);

        $html = (string) $engine->render('@blog/index');

        $this->assertSame('blog-layoutblog-header[blog-index:blog-post:blog-header]', $html);
    }

    public function testOptionalLookupPreservesTheNamespaceForSubsequentRenders(): void
    {
        $engine = $this->engine(['header.phtml' => 'app-header'], [
            'index.phtml' => "<?= \$v->inc('header') ?>",
            'header.phtml' => 'blog-header',
        ]);

        $file = $engine->resolveIfExists('blog::index');
        $this->assertNotNull($file);
        $this->assertSame('blog-header', (string) $engine->render('blog::index'));
        $this->assertSame($file, $engine->resolveIfExists('blog::index'));
    }

    public function testEachTemplatesResolveInTheCallingTemplateNamespace(): void
    {
        $engine = $this->engine([
            'item.phtml' => 'app-item',
            'empty.phtml' => 'app-empty',
        ], [
            'index.phtml' => "<?= \$v->each([1], 'item') ?>|<?= \$v->each([], 'item', empty: 'empty') ?>",
            'item.phtml' => 'blog-item',
            'empty.phtml' => 'blog-empty',
        ]);

        $this->assertSame('blog-item|blog-empty', (string) $engine->render('@blog/index'));
    }

    public function testNestedLayoutsResolveInTheirOwnNamespace(): void
    {
        $engine = $this->engine([
            'inner.phtml' => 'app-inner[<?= $v->content() ?>]',
            'outer.phtml' => 'app-outer[<?= $v->content() ?>]',
        ], [
            'index.phtml' => "<?php \$v->layout('inner'); ?>page",
            'inner.phtml' => "<?php \$v->layout('outer'); ?>blog-inner[<?= \$v->content() ?>]",
            'outer.phtml' => 'blog-outer[<?= $v->content() ?>]',
        ]);

        $this->assertSame('blog-outer[blog-inner[page]]', (string) $engine->render('@blog/index'));
    }

    public function testExplicitNamespacesAreNeverRewritten(): void
    {
        $engine = $this->engine(['shared.phtml' => 'app-shared'], [
            'index.phtml' => "<?= \$v->inc('@app/shared') ?>",
        ]);

        $this->assertSame('app-shared', (string) $engine->render('@blog/index'));
    }

    public function testColonNamespacedTemplatesCarryTheirNamespace(): void
    {
        $engine = $this->engine(['post.phtml' => 'app-post'], [
            'index.phtml' => "<?= \$v->inc('post') ?>",
            'post.phtml' => 'blog-post',
        ]);

        $this->assertSame('blog-post', (string) $engine->render('blog::index'));
    }

    public function testGlobalTemplatesKeepGlobalReferences(): void
    {
        $engine = $this->engine([
            'index.phtml' => "<?= \$v->inc('post') ?>",
            'post.phtml' => 'app-post',
        ], ['post.phtml' => 'blog-post']);

        $this->assertSame('app-post', (string) $engine->render('index'));
    }

    public function testTheRenderLayoutArgumentRemainsCallerInput(): void
    {
        $engine = $this->engine(['layout.phtml' => 'app-layout[<?= $v->content() ?>]'], [
            'index.phtml' => 'page',
            'layout.phtml' => 'blog-layout[<?= $v->content() ?>]',
        ]);

        $this->assertSame('app-layout[page]', (string) $engine->render('@blog/index', layout: 'layout'));
    }

    public function testNestedRendersDoNotInheritTheCallingTemplateNamespace(): void
    {
        $engine = $this->engine(['shared.phtml' => 'app-shared'], [
            'index.phtml' => "<?= \$engine->render('shared') ?>",
            'shared.phtml' => 'blog-shared',
        ]);

        $this->assertSame('app-shared', (string) $engine->render('@blog/index', ['engine' => $engine]));
    }

    public function testMissingRelativeTemplatesDoNotFallBackToTheGlobalNamespace(): void
    {
        $engine = $this->engine(['missing.phtml' => 'app-missing'], ['index.phtml' => "<?= \$v->inc('missing') ?>"]);

        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('@blog/missing');
        $engine->render('@blog/index');
    }

    /**
     * @param array<string,string> $appFiles
     * @param array<string,string> $blogFiles
     */
    private function engine(array $appFiles, array $blogFiles): ViewEngine
    {
        $appDir = $this->views($appFiles);
        $engine = new ViewEngine($appDir);
        $engine->addPath('app', $appDir);
        $engine->addPath('blog', $this->views($blogFiles));

        return $engine;
    }
}
