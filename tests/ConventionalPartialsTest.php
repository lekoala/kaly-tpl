<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests;

use Kaly\Tpl\ViewEngine;
use Kaly\Tpl\ViewException;
use Kaly\Tpl\ViewUsageException;
use PHPUnit\Framework\TestCase;

final class ConventionalPartialsTest extends TestCase
{
    use TemporaryViews;

    public function testPartialUsesThePartialsDirectoryAndBasenameVariable(): void
    {
        $dir = $this->views([
            'index.phtml' => "<?= \$v->partial(\$user, 'admin/user', data: ['compact' => true]) ?>",
            'partials/admin/user.phtml' => "<?= \$v->e(\$user['name']) ?>:<?= \$compact ? 'compact' : 'full' ?>",
        ]);

        $html = (string) (new ViewEngine($dir))->render('index', ['user' => ['name' => 'Ada']]);

        $this->assertSame('Ada:compact', $html);
    }

    public function testPartialsRenderGeneratorsOnceWithLoopMetadata(): void
    {
        $dir = $this->views([
            'index.phtml' => "<?= \$v->partials(\$cards, 'card') ?>",
            'partials/card.phtml' =>
                "<?= \$v->e(\$card) ?>:<?= \$v->e(\$key) ?>"
                    . ":<?= \$loop->first() ? 'first' : 'not-first' ?>"
                    . ":<?= \$loop->last() ? 'last' : 'not-last' ?>;",
        ]);
        $cards = (static function (): \Generator {
            yield 'a' => 'first-card';
            yield 'b' => 'last-card';
        })();

        $html = (string) (new ViewEngine($dir))->render('index', ['cards' => $cards]);

        $this->assertSame('first-card:a:first:not-last;last-card:b:not-first:last;', $html);
    }

    public function testConventionalEmptyTemplateIsOptionalAndReceivesExtraData(): void
    {
        $dir = $this->views([
            'index.phtml' => "<?= \$v->partials(\$cards, 'card', data: ['label' => 'No cards']) ?>",
            'partials/card.phtml' => 'unexpected',
        ]);
        $engine = new ViewEngine($dir);

        $this->assertSame('', (string) $engine->render('index', ['cards' => []]));

        file_put_contents($dir . '/partials/card.empty.phtml', '<?= $v->e($label) ?>');

        $this->assertSame('No cards', (string) $engine->render('index', ['cards' => []]));
    }

    public function testMissingPartialIsAnErrorWhenAnItemMustBeRendered(): void
    {
        $dir = $this->views([
            'index.phtml' => "<?= \$v->partials(\$cards, 'card') ?>",
        ]);

        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('partials/card');
        (new ViewEngine($dir))->render('index', ['cards' => ['card']]);
    }

    public function testNamespacedCallsResolveByConventionInTheCallingNamespace(): void
    {
        $appDir = $this->views([
            'partials/user.phtml' => 'app-user:<?= $v->e($user) ?>;',
        ]);
        $blogDir = $this->views([
            'index.phtml' =>
                "<?= \$v->partial(\$post, 'post') ?>|"
                    . "<?= \$v->partials(\$users, 'admin/user') ?>|"
                    . "<?= \$v->partials(\$users, '@app/user') ?>",
            'partials/post.phtml' => 'blog-post:<?= $v->e($post) ?>',
            'partials/admin/user.phtml' => 'blog-admin-user:<?= $v->e($user) ?>;',
        ]);
        $engine = new ViewEngine($appDir);
        $engine->addPath('app', $appDir);
        $engine->addPath('blog', $blogDir);

        $html = (string) $engine->render('@blog/index', [
            'post' => 'hello',
            'users' => ['ada', 'grace'],
        ]);

        $this->assertSame(
            'blog-post:hello|blog-admin-user:ada;blog-admin-user:grace;|app-user:ada;app-user:grace;',
            $html,
        );
    }

    public function testColonNamespacedCallsUseTheConventionalPartialsDirectory(): void
    {
        $adminDir = $this->views([
            'index.phtml' => "<?= \$v->partials(\$users, 'admin::user') ?>",
            'partials/user.phtml' => 'admin-user:<?= $v->e($user) ?>;',
        ]);
        $engine = new ViewEngine($adminDir);
        $engine->addPath('admin', $adminDir);

        $html = (string) $engine->render('admin::index', ['users' => ['ada']]);

        $this->assertSame('admin-user:ada;', $html);
    }

    public function testOrderedTemplatePathsOverridePartialsAndFallBackForEmptyTemplates(): void
    {
        $packageDir = $this->views([
            'index.phtml' => "<?= \$v->partials(\$cards, '@ui/card') ?>",
            'partials/card.phtml' => 'package-card',
            'partials/card.empty.phtml' => 'package-empty',
        ]);
        $applicationDir = $this->views([
            'partials/card.phtml' => 'application-card',
        ]);
        $engine = new ViewEngine($packageDir);
        $engine->addPath('ui', $packageDir);
        $engine->prependPath('ui', $applicationDir);

        $this->assertSame('application-card', (string) $engine->render('index', ['cards' => ['card']]));
        $this->assertSame('package-empty', (string) $engine->render('index', ['cards' => []]));
    }

    public function testPartialDataCannotOverrideTheConventionalVariable(): void
    {
        $dir = $this->views([
            'index.phtml' => "<?= \$v->partial(\$card, 'card', data: ['card' => 'override']) ?>",
            'partials/card.phtml' => 'card',
        ]);

        $this->expectException(ViewUsageException::class);
        $this->expectExceptionMessage('Partial data conflicts with the conventional variable "card".');
        (new ViewEngine($dir))->render('index', ['card' => 'card']);
    }

    public function testPartialsDataCannotOverrideLoopVariables(): void
    {
        $dir = $this->views([
            'index.phtml' => "<?= \$v->partials(\$cards, 'card', data: ['loop' => 'override']) ?>",
            'partials/card.phtml' => 'card',
        ]);

        $this->expectException(ViewUsageException::class);
        $this->expectExceptionMessage('Loop data conflicts with variables set by each(): "loop".');
        (new ViewEngine($dir))->render('index', ['cards' => ['card']]);
    }

    public function testInvalidConventionalVariableNamesAreRejected(): void
    {
        $dir = $this->views([
            'index.phtml' => "<?= \$v->partial(\$card, 'admin/user-card') ?>",
        ]);

        $this->expectException(ViewUsageException::class);
        $this->expectExceptionMessage('Invalid conventional partial variable name "user-card".');
        (new ViewEngine($dir))->render('index', ['card' => 'card']);
    }

    public function testAnInvalidOptionalEmptyTemplateIsNotTreatedAsAbsent(): void
    {
        $outside = $this->views(['card.empty.phtml' => 'outside']);
        $packageDir = $this->views([
            'index.phtml' => "<?= \$v->partials(\$cards, '@ui/card') ?>",
            'partials/card.phtml' => 'card',
        ]);
        $fallbackDir = $this->views([
            'partials/card.empty.phtml' => 'fallback-empty',
        ]);
        $this->symlinkOrSkip($outside . '/card.empty.phtml', $packageDir . '/partials/card.empty.phtml');
        $engine = new ViewEngine($packageDir);
        $engine->addPath('ui', $packageDir);
        $engine->appendPath('ui', $fallbackDir);

        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('View "@ui/partials/card.empty" resolves outside of its namespace.');
        $engine->render('index', ['cards' => []]);
    }

    public function testPartialsStillGenerateManagedDocblocks(): void
    {
        $dir = $this->views([
            'index.phtml' => "<?= \$v->partials(\$cards, 'card') ?>",
            'partials/card.phtml' => '<?= $v->e($card->title) ?>',
        ]);
        $card = new \stdClass();
        $card->title = 'Hello';
        $engine = (new ViewEngine($dir))->autoDocblock();

        $this->assertSame('HelloHello', (string) $engine->render('index', ['cards' => [$card, $card]]));

        $docblock = (string) file_get_contents($dir . '/partials/card.phtml');
        $this->assertStringContainsString(' * @var \stdClass $card' . "\n", $docblock);
        $this->assertStringContainsString(' * @var \Kaly\Tpl\Loop $loop' . "\n", $docblock);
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
