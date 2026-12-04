<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests;

use Kaly\Tpl\ViewEngine;
use Kaly\Tpl\ViewException;
use Kaly\Tpl\ViewUsageException;
use PHPUnit\Framework\TestCase;

final class OrderedTemplatePathsTest extends TestCase
{
    use TemporaryViews;

    public function testAddPathReplacesEveryOrderedPath(): void
    {
        $package = $this->views(['card.phtml' => 'package']);
        $override = $this->views(['card.phtml' => 'override']);
        $replacement = $this->views(['other.phtml' => 'replacement']);
        $view = (new ViewEngine($package))
            ->addPath('ui', $package)
            ->prependPath('ui', $override);

        $this->assertSame('override', (string) $view->render('@ui/card'));

        $view->addPath('ui', $replacement);

        $this->assertFalse($view->exists('@ui/card'));
        $this->assertSame('replacement', (string) $view->render('@ui/other'));
    }

    public function testAddPathInvalidatesTheCacheEvenWhenRegisteringTheSamePathAgain(): void
    {
        $root = $this->views([
            'a.phtml' => 'a',
            'b.phtml' => 'b',
        ]);
        $this->symlinkOrSkip($root . '/a.phtml', $root . '/card.phtml');
        $view = new ViewEngine($root);

        $this->assertSame('a', (string) $view->render('card'));

        unlink($root . '/card.phtml');
        $this->symlinkOrSkip($root . '/b.phtml', $root . '/card.phtml');
        clearstatcache();
        $view->addPath('', $root);

        $this->assertSame('b', (string) $view->render('card'));
    }

    public function testPrependPathOverridesOnlyTemplatesPresentInTheApplication(): void
    {
        $package = $this->views([
            'customers/list.phtml' => 'package-list',
            'customers/show.phtml' => 'package-show',
        ]);
        $application = $this->views([
            'customers/list.phtml' => 'application-list',
        ]);
        $view = (new ViewEngine($package))
            ->addPath('admin', $package)
            ->prependPath('admin', $application);

        $this->assertSame('application-list', (string) $view->render('@admin/customers/list'));
        $this->assertSame('package-show', (string) $view->render('@admin/customers/show'));
    }

    public function testAppendPathHasLowerPriorityThanThePackagePath(): void
    {
        $package = $this->views(['card.phtml' => 'package']);
        $fallback = $this->views([
            'card.phtml' => 'fallback',
            'extra.phtml' => 'fallback-extra',
        ]);
        $view = (new ViewEngine($package))
            ->addPath('ui', $package)
            ->appendPath('ui', $fallback);

        $this->assertSame('package', (string) $view->render('@ui/card'));
        $this->assertSame('fallback-extra', (string) $view->render('@ui/extra'));
    }

    public function testPrependingAnOverrideInvalidatesACachedResolution(): void
    {
        $package = $this->views(['card.phtml' => 'package']);
        $application = $this->views(['card.phtml' => 'application']);
        $view = (new ViewEngine($package))->addPath('ui', $package);

        $this->assertSame('package', (string) $view->render('@ui/card'));
        $this->assertSame('application', (string) $view->prependPath('ui', $application)->render('@ui/card'));
    }

    public function testReRegisteringAPathMovesItsPriorityWithoutDuplicatingIt(): void
    {
        $application = $this->views(['card.phtml' => 'application']);
        $package = $this->views(['card.phtml' => 'package']);
        $fallback = $this->views(['card.phtml' => 'fallback']);
        $view = (new ViewEngine($package))
            ->addPath('ui', $package)
            ->prependPath('ui', $application)
            ->appendPath('ui', $fallback);

        $this->assertSame('application', (string) $view->render('@ui/card'));
        $this->assertSame('fallback', (string) $view->prependPath('ui', $fallback)->render('@ui/card'));
        $this->assertSame('application', (string) $view->appendPath('ui', $fallback)->render('@ui/card'));
    }

    public function testDebugModeDetectsAnOverrideCreatedAfterTheFirstResolution(): void
    {
        $package = $this->views(['card.phtml' => 'package']);
        $application = $this->views(['.keep' => '']);
        $view = (new ViewEngine($package))
            ->addPath('ui', $package)
            ->prependPath('ui', $application)
            ->debug();

        $this->assertSame('package', (string) $view->render('@ui/card'));
        file_put_contents($application . '/card.phtml', 'application');

        $this->assertSame('application', (string) $view->render('@ui/card'));
    }

    public function testUnknownNamespacesAndParentSegmentsAreStillRejected(): void
    {
        $dir = $this->views(['index.phtml' => 'index']);
        $view = new ViewEngine($dir);

        try {
            $view->render('@missing/index');
            $this->fail('Expected the unknown namespace to be rejected.');
        } catch (ViewUsageException $exception) {
            $this->assertSame('Unknown view namespace "missing".', $exception->getMessage());
        }

        $this->expectException(ViewUsageException::class);
        $this->expectExceptionMessage('Invalid template name "../index".');

        $view->render('../index');
    }

    public function testSymlinkOutsideAHighPriorityRootDoesNotFallBack(): void
    {
        $outside = $this->views(['card.phtml' => 'outside']);
        $package = $this->views(['.keep' => '']);
        $fallback = $this->views(['card.phtml' => 'fallback']);

        $this->symlinkOrSkip($outside . '/card.phtml', $package . '/card.phtml');

        $view = (new ViewEngine($package))
            ->addPath('ui', $package)
            ->appendPath('ui', $fallback);

        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('View "@ui/card" resolves outside of its namespace.');

        $view->render('@ui/card');
    }

    public function testSymlinkedDirectoryOutsideARootDoesNotFallBack(): void
    {
        $outside = $this->views(['.keep' => '']);
        $package = $this->views(['.keep' => '']);
        $fallback = $this->views(['card.phtml' => 'fallback']);
        $this->symlinkOrSkip($outside, $package . '/card.phtml');
        $view = (new ViewEngine($package))
            ->addPath('ui', $package)
            ->appendPath('ui', $fallback);

        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('View "@ui/card" resolves outside of its namespace.');

        $view->render('@ui/card');
    }

    public function testAnOverrideRenderingFailureIsNotMaskedByThePackageTemplate(): void
    {
        $package = $this->views(['card.phtml' => 'package']);
        $application = $this->views(['card.phtml' => '<?php throw new \RuntimeException("override failed") ?>']);
        $view = (new ViewEngine($package))
            ->addPath('ui', $package)
            ->prependPath('ui', $application);

        try {
            $view->render('@ui/card');
            $this->fail('Expected the override failure to be rethrown.');
        } catch (ViewException $exception) {
            $this->assertSame('override failed', $exception->getPrevious()?->getMessage());
            $this->assertSame(['@ui/card'], $exception->templateStack());
        }
    }

    public function testClonedEnginesDoNotSharePrependedPaths(): void
    {
        $package = $this->views(['card.phtml' => 'package']);
        $application = $this->views(['card.phtml' => 'application']);
        $view = (new ViewEngine($package))->addPath('ui', $package);
        $copy = clone $view;

        $copy->prependPath('ui', $application);

        $this->assertSame('package', (string) $view->render('@ui/card'));
        $this->assertSame('application', (string) $copy->render('@ui/card'));
    }

    public function testBothNamespaceSyntaxesUseTheSameOrderedResolution(): void
    {
        $package = $this->views(['card.phtml' => 'package']);
        $application = $this->views(['card.phtml' => 'application']);
        $view = (new ViewEngine($package))
            ->addPath('ui', $package)
            ->prependPath('ui', $application);

        $this->assertSame('application', (string) $view->render('@ui/card'));
        $this->assertSame('application', (string) $view->render('ui::card'));
    }

    public function testLayoutsAndPartialsUseTheSameOrderedResolution(): void
    {
        $package = $this->views([
            'page.phtml' => "<?= \$v->inc('@ui/partials/card') ?>",
            'layouts/app.phtml' => 'package-layout[<?= $v->content() ?>]',
            'partials/card.phtml' => 'package-partial',
        ]);
        $application = $this->views([
            'partials/card.phtml' => 'application-partial',
        ]);
        $view = (new ViewEngine($package))
            ->addPath('ui', $package)
            ->prependPath('ui', $application);

        $html = (string) $view->render('@ui/page', layout: '@ui/layouts/app');

        $this->assertSame('package-layout[application-partial]', trim($html));
    }

    public function testEachTemplatesUseTheSameOrderedResolution(): void
    {
        $package = $this->views([
            'index.phtml' => "<?= \$v->each(\$items, '@ui/item', as: 'item') ?>",
            'item.phtml' => '<?= $v->e($item) ?>:package;',
        ]);
        $application = $this->views([
            'item.phtml' => '<?= $v->e($item) ?>:application;',
        ]);
        $view = (new ViewEngine($package))
            ->addPath('ui', $package)
            ->prependPath('ui', $application);

        $this->assertSame('x:application;', trim((string) $view->render('@ui/index', ['items' => ['x']])));
    }

    public function testInvalidPathsAndNamespacesAreStillRejected(): void
    {
        $dir = $this->views(['index.phtml' => 'index']);
        $view = new ViewEngine($dir);

        try {
            $view->prependPath('bad namespace', $dir);
            $this->fail('Expected the invalid namespace to be rejected.');
        } catch (ViewUsageException $exception) {
            $this->assertSame('Invalid view namespace "bad namespace".', $exception->getMessage());
        }

        $this->expectException(ViewUsageException::class);
        $this->expectExceptionMessage('Invalid view path');

        $view->appendPath('ui', $dir . '/missing');
    }

    private function symlinkOrSkip(string $target, string $link): void
    {
        set_error_handler(static fn(): bool => true);
        try {
            $symlinked = symlink($target, $link);
        } finally {
            restore_error_handler();
        }

        if (!$symlinked) {
            $this->markTestSkipped('Symlinks are not available.');
        }
    }
}
