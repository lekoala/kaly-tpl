<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests;

use Kaly\Tpl\TemplateDocblocker;
use Kaly\Tpl\ViewEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Integration coverage for generation, merging and filesystem safety. The cases
 * stay in one fixture-oriented test class, so the generic method-count threshold is
 * intentionally exceeded.
 *
 * @mago-expect lint:too-many-methods
 */
final class TemplateDocblockerTest extends TestCase
{
    use TemporaryViews;

    public function testGenericUnionsSurviveRepeatedRenders(): void
    {
        $file = $this->managed(' * @var array<string, int|string> $counts');
        $blocker = TemplateDocblocker::syncManaged();

        $blocker->update($file, ['counts' => ['a' => 1]]);
        $blocker->update($file, ['counts' => ['b' => 'x']]);

        $this->assertStringContainsString(
            " * @var array<string, int|string> \$counts\n",
            (string) file_get_contents($file),
        );
    }

    public function testInferredTypesNeverDegradeMorePreciseWrittenTypes(): void
    {
        $file = $this->managed(implode("\n", [
            ' * @var array<string, int> $counts',
            ' * @var list<\stdClass> $users',
            ' * @var non-empty-string $title',
            ' * @var iterable<int, string> $rows',
            ' * @var string[] $tags',
            ' * @var iterable<int, string> $items',
            ' * @var iterable $any',
        ]));

        TemplateDocblocker::syncManaged()->update($file, [
            'counts' => ['a' => 1],
            'users' => [new \stdClass()],
            'title' => 'Hello',
            'rows' => new \ArrayIterator(['x']),
            'tags' => ['a'],
            'items' => ['a'],
            'any' => ['a'],
        ]);

        $contents = (string) file_get_contents($file);
        $this->assertStringContainsString(" * @var array<string, int> \$counts\n", $contents);
        $this->assertStringContainsString(" * @var list<\\stdClass> \$users\n", $contents);
        $this->assertStringContainsString(" * @var non-empty-string \$title\n", $contents);
        $this->assertStringContainsString(" * @var iterable<int, string> \$rows\n", $contents);
        $this->assertStringContainsString(" * @var string[] \$tags\n", $contents);
        $this->assertStringContainsString(" * @var iterable<int, string> \$items\n", $contents);
        $this->assertStringContainsString(" * @var iterable \$any\n", $contents);
    }

    public function testNewObservedTypesStillWidenWrittenTypes(): void
    {
        $file = $this->managed(' * @var list<\stdClass> $users');

        TemplateDocblocker::syncManaged()->update($file, ['users' => null]);

        $this->assertStringContainsString(" * @var list<\\stdClass>|null \$users\n", (string) file_get_contents($file));
    }

    public function testUnparsedLinesAndDescriptionsAreKept(): void
    {
        $file = $this->managed(implode("\n", [
            ' * @var \stdClass $user the signed-in user',
            ' * @phpstan-var array{id: int} $row',
            ' * Rendered by the account controller.',
        ]));

        TemplateDocblocker::syncManaged()->update($file, ['user' => new \stdClass()]);

        $contents = (string) file_get_contents($file);
        $this->assertStringContainsString(" * @var \\stdClass \$user the signed-in user\n", $contents);
        $this->assertStringContainsString(" * @phpstan-var array{id: int} \$row\n", $contents);
        $this->assertStringContainsString(" * Rendered by the account controller.\n", $contents);
    }

    public function testClosureTypesAreInferredWithTheirSignature(): void
    {
        $file = $this->views(['index.phtml' => 'body']) . '/index.phtml';

        TemplateDocblocker::syncManaged()->update($file, [
            'url' => fn(string $page, array $params = []): string => $page,
        ]);

        $this->assertStringContainsString(
            ' * @var callable(string, array=): string $url' . "\n",
            (string) file_get_contents($file),
        );
    }

    public function testWrittenCallableSignaturesAreNotWidenedByRuntimeInference(): void
    {
        $file = $this->managed(' * @var callable(string, array<string,mixed>=): string $url');

        TemplateDocblocker::syncManaged()->update($file, [
            'url' => fn(string $page, array $params = []): string => $page,
        ]);

        $contents = (string) file_get_contents($file);
        $this->assertStringContainsString(" * @var callable(string, array<string,mixed>=): string \$url\n", $contents);
    }

    public function testReflectedCallableSignaturesReplacePreviouslyGeneratedClosureTypes(): void
    {
        $file = $this->managed(' * @var \\Closure $url');

        TemplateDocblocker::syncManaged()->update($file, [
            'url' => fn(string $page): string => $page,
        ]);

        $contents = (string) file_get_contents($file);
        $this->assertStringContainsString(" * @var callable(string): string \$url\n", $contents);
        $this->assertStringNotContainsString('\\Closure $url', $contents);
    }

    public function testIncompatibleCallableSignaturesAccumulateAndSynchronizationIsIdempotent(): void
    {
        $file = $this->views(['index.phtml' => 'body']) . '/index.phtml';
        $blocker = TemplateDocblocker::syncManaged();

        $blocker->update($file, ['url' => fn(string $page): string => $page]);
        $blocker->update($file, ['url' => fn(int $page): int => $page]);

        $contents = (string) file_get_contents($file);
        $this->assertStringContainsString(
            ' * @var (callable(string): string)|(callable(int): int) $url' . "\n",
            $contents,
        );
        $this->assertFalse($blocker->update($file, ['url' => fn(int $page): int => $page]));
        $this->assertSame($contents, file_get_contents($file));
    }

    public function testNullableCallableReturnTypesAreGrouped(): void
    {
        $file = $this->views(['index.phtml' => 'body']) . '/index.phtml';

        TemplateDocblocker::syncManaged()->update($file, ['url' => fn(): ?string => null]);

        $this->assertStringContainsString(
            ' * @var callable(): (string|null) $url' . "\n",
            (string) file_get_contents($file),
        );
    }

    public function testNullableBroadCallableTypesAreNormalizedBeforeReplacement(): void
    {
        $file = $this->managed(' * @var ?callable $url');

        TemplateDocblocker::syncManaged()->update($file, ['url' => fn(string $page): string => $page]);

        $this->assertStringContainsString(
            ' * @var null|(callable(string): string) $url' . "\n",
            (string) file_get_contents($file),
        );
    }

    public function testEmptyArrayObservationDoesNotEraseRefinedCollectionTypes(): void
    {
        $file = $this->managed(implode("\n", [
            ' * @var list<\stdClass> $users',
            ' * @var array<string, \stdClass> $postsBySlug',
            ' * @var array $history',
        ]));

        TemplateDocblocker::syncManaged()->update($file, [
            'users' => [],
            'postsBySlug' => [],
            'history' => [new \stdClass()],
        ]);

        $contents = (string) file_get_contents($file);
        $this->assertStringContainsString(" * @var list<\\stdClass> \$users\n", $contents);
        $this->assertStringContainsString(" * @var array<string, \\stdClass> \$postsBySlug\n", $contents);
        $this->assertStringContainsString(" * @var list<\\stdClass> \$history\n", $contents);
        $this->assertStringNotContainsString('array|list', $contents);
    }

    public function testInferredCollectionsDoNotWidenRefinedWrittenForms(): void
    {
        $file = $this->managed(implode("\n", [
            ' * @var string[] $tags',
            ' * @var array<string, int|string> $counts',
        ]));

        TemplateDocblocker::syncManaged()->update($file, [
            'tags' => ['a', 'b'],
            'counts' => ['a' => 1],
        ]);

        $contents = (string) file_get_contents($file);
        $this->assertStringContainsString(" * @var string[] \$tags\n", $contents);
        $this->assertStringContainsString(" * @var array<string, int|string> \$counts\n", $contents);
    }

    public function testAMultiFieldShapeIsPreservedWhenObservedKeysAndValuesMatch(): void
    {
        $file = $this->managed(' * @var array{title: string, count: int, active: bool} $card');

        TemplateDocblocker::syncManaged()->update($file, [
            'card' => ['title' => 'Hello', 'count' => 3, 'active' => true],
        ]);

        $this->assertStringContainsString(
            " * @var array{title: string, count: int, active: bool} \$card\n",
            (string) file_get_contents($file),
        );
    }

    public function testAShapeIsNotConfirmedWhenObservedKeysDoNotMatch(): void
    {
        $file = $this->managed(' * @var array{title: string} $card');

        TemplateDocblocker::syncManaged()->update($file, [
            'card' => ['name' => 'Hello'],
        ]);

        $this->assertStringContainsString(
            " * @var array{title: string}|array{name: string} \$card\n",
            (string) file_get_contents($file),
        );
    }

    public function testConditionalVariablesAreDocumentedOnlyWhenReferenced(): void
    {
        $used = $this->views(['index.phtml' => '<?= $csrfToken ?>']) . '/index.phtml';
        $unused = $this->views(['index.phtml' => '<?= $v->e($title) ?>']) . '/index.phtml';
        $commentOnly =
            $this->views(['index.phtml' => '<?php // $csrfToken is set by the controller ?>body']) . '/index.phtml';
        $blocker = TemplateDocblocker::syncManaged();

        $blocker->update($used, ['title' => 'Hi', 'csrfToken' => bin2hex(random_bytes(4))], ['csrfToken']);
        $blocker->update($unused, ['title' => 'Hi', 'csrfToken' => bin2hex(random_bytes(4))], ['csrfToken']);
        $blocker->update($commentOnly, ['title' => 'Hi', 'csrfToken' => bin2hex(random_bytes(4))], ['csrfToken']);

        $this->assertStringContainsString(" * @var string \$csrfToken\n", (string) file_get_contents($used));
        $this->assertStringNotContainsString('$csrfToken', (string) file_get_contents($unused));
        $this->assertStringNotContainsString('@var string $csrfToken', (string) file_get_contents($commentOnly));
        // Explicit variables and $v are documented regardless of the reference scan.
        $this->assertStringContainsString(" * @var string \$title\n", (string) file_get_contents($unused));
    }

    public function testStaleConditionalAnnotationsArePrunedButDescribedOnesKept(): void
    {
        $body = '<?= $v->e($title) ?>';
        $file = $this->managed(implode("\n", [
            ' * @var string $csrfToken',
            ' * @var \\stdClass $auth the signed-in user',
        ]));
        $contents = (string) file_get_contents($file);
        $contents = str_replace('?>' . "\n" . 'body', '?>' . $body, $contents);
        file_put_contents($file, $contents);

        TemplateDocblocker::syncManaged()->update(
            $file,
            ['title' => 'Hi', 'csrfToken' => bin2hex(random_bytes(4)), 'auth' => new \stdClass()],
            ['csrfToken', 'auth'],
        );

        $result = (string) file_get_contents($file);
        $this->assertStringNotContainsString("\$csrfToken\n", $result);
        $this->assertStringContainsString(" * @var \\stdClass \$auth the signed-in user\n", $result);
    }

    public function testFilesOutsideAllowedRootsAreNeverRewritten(): void
    {
        $inside = $this->views(['inside.phtml' => 'body']);
        $outside = $this->views(['outside.phtml' => 'body']) . '/outside.phtml';
        $blocker = TemplateDocblocker::syncManaged(allowedRoots: [$inside]);

        $this->assertTrue($blocker->update($inside . '/inside.phtml', ['title' => 'Hi']));
        $this->assertFalse($blocker->update($outside, ['title' => 'Hi']));
        $this->assertSame('body', file_get_contents($outside));

        $none = TemplateDocblocker::syncManaged(allowedRoots: []);
        $this->assertFalse($none->update($inside . '/inside.phtml', ['other' => 1]));
    }

    public function testDirectUpdateFollowsASymlinkBeforeReplacingAtomically(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows symlink creation requires additional privileges.');
        }

        $inside = $this->views(['index.phtml' => 'body']);
        $outsideDir = $this->views([]);
        mkdir($outsideDir);
        $target = $inside . '/index.phtml';
        $link = $outsideDir . '/link.phtml';
        $this->assertTrue(symlink($target, $link));

        $blocker = TemplateDocblocker::syncManaged(allowedRoots: [$inside]);
        $this->assertTrue($blocker->update($link, ['title' => 'Hi']));

        $this->assertTrue(is_link($link));
        $this->assertStringContainsString('@kaly-template', (string) file_get_contents($target));
    }

    public function testVendorFilesBelowABroadRootAreNeverRewrittenByDefault(): void
    {
        $dir = $this->views([
            'index.phtml' => '<?= $v->e($title) ?>',
            'vendor/pkg/card.phtml' => '<?= $v->e($title) ?>',
        ]);
        $engine = (new ViewEngine($dir))->autoDocblock();

        // The application template under the broad root is rewritten...
        $engine->render('index', ['title' => 'hi']);
        $this->assertStringContainsString('@kaly-template', (string) file_get_contents($dir . '/index.phtml'));

        // ...but the resolved vendor file below the same root is not, even though
        // its registered root is the broad application root.
        $this->assertSame('hi', (string) $engine->render('vendor/pkg/card', ['title' => 'hi']));
        $this->assertSame('<?= $v->e($title) ?>', file_get_contents($dir . '/vendor/pkg/card.phtml'));
    }

    public function testRegisteredVendorRootIsNeverRewrittenByDefault(): void
    {
        $dir = $this->views(['vendor/pkg/card.phtml' => '<?= $v->e($title) ?>']);
        $engine = (new ViewEngine($dir))
            ->addPath('ven', $dir . '/vendor/pkg')
            ->autoDocblock();

        $this->assertSame('hi', (string) $engine->render('@ven/card', ['title' => 'hi']));
        $this->assertSame('<?= $v->e($title) ?>', file_get_contents($dir . '/vendor/pkg/card.phtml'));
    }

    public function testExplicitRootsStillExcludeVendoredSubtreesUnlessRootPointsInsideVendor(): void
    {
        $dir = $this->views([
            'index.phtml' => 'body',
            'vendor/pkg/card.phtml' => 'body',
        ]);
        $card = $dir . '/vendor/pkg/card.phtml';

        $broad = TemplateDocblocker::syncManaged(allowedRoots: [$dir]);
        $this->assertFalse($broad->update($card, ['title' => 'Hi']));
        $this->assertSame('body', file_get_contents($card));

        // Nested roots: the longest match wins, so explicitly permitting the
        // vendor package root itself allows its templates.
        $nested = TemplateDocblocker::syncManaged(allowedRoots: [$dir, $dir . '/vendor/pkg']);
        $this->assertTrue($nested->update($card, ['title' => 'Hi']));
        $this->assertStringContainsString('@kaly-template', (string) file_get_contents($card));
    }

    public function testRewriteLeavesNoTemporaryFileBehind(): void
    {
        $dir = $this->views(['index.phtml' => 'body']);
        $file = $dir . '/index.phtml';

        $this->assertTrue(TemplateDocblocker::syncManaged()->update($file, ['title' => 'Hi']));
        $leftovers = glob($dir . '/.kaly-tpl-*');
        $this->assertSame([], $leftovers === false ? [] : $leftovers);
    }

    public function testRewritePreservesFilePermissions(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows does not expose POSIX permission bits.');
        }

        $file = $this->views(['index.phtml' => 'body']) . '/index.phtml';
        chmod($file, 0o640);
        $owner = fileowner($file);
        $group = filegroup($file);

        $this->assertTrue(TemplateDocblocker::syncManaged()->update($file, ['title' => 'Hi']));
        $this->assertSame(0o640, fileperms($file) & 0o777);
        $this->assertSame($owner, fileowner($file));
        $this->assertSame($group, filegroup($file));
    }

    public function testLargeCollectionIsDocumentedWithItsElementType(): void
    {
        $file = $this->views(['index.phtml' => 'body']) . '/index.phtml';
        $posts = array_map(fn(int $i): \stdClass => new \stdClass(), range(1, 100));

        TemplateDocblocker::syncManaged()->update($file, ['posts' => $posts]);

        $this->assertStringContainsString(" * @var list<\\stdClass> \$posts\n", (string) file_get_contents($file));
    }

    public function testReadOnlyTemplatesAreLeftAloneWithoutThrowing(): void
    {
        $file = $this->views(['index.phtml' => 'body']) . '/index.phtml';
        chmod($file, 0o444);
        try {
            if (is_writable($file)) {
                $this->markTestSkipped('chmod does not make this file read-only on this platform/user.');
            }

            $changed = TemplateDocblocker::syncManaged()->update($file, ['title' => 'Hi']);

            $this->assertFalse($changed);
            $this->assertSame('body', file_get_contents($file));
        } finally {
            chmod($file, 0o666);
        }
    }

    public function testAutoDocblockWorksWithoutDebugAndNeverWritesVendorTemplates(): void
    {
        $dir = $this->views(['index.phtml' => '<?= $v->e($title) ?>']);
        $engine = (new ViewEngine($dir))->autoDocblock();

        $this->assertSame('hi', (string) $engine->render('index', ['title' => 'hi']));
        $this->assertStringContainsString(
            " * @var string \$title\n",
            (string) file_get_contents($dir . '/index.phtml'),
        );

        $disabled = (new ViewEngine($dir))->autoDocblock(true, allowedRoots: []);
        $before = (string) file_get_contents($dir . '/index.phtml');
        $disabled->render('index', ['title' => 'again']);
        $this->assertSame($before, file_get_contents($dir . '/index.phtml'));
    }

    public function testEmptyThenUnknownThenHomogeneousRendersNeverNarrowToAList(): void
    {
        $file = $this->views(['index.phtml' => 'body']) . '/index.phtml';
        $blocker = TemplateDocblocker::syncManaged();

        // Render 1: empty observation — no element information either way.
        $blocker->update($file, ['items' => []]);
        $this->assertStringContainsString(" * @var array \$items\n", (string) file_get_contents($file));

        // Render 2: heterogeneous observation — unknown elements, persisted as such
        // (not collapsed to the bare `array` of render 1).
        $blocker->update($file, ['items' => [1, 'a', 1.5, true, null]]);
        $this->assertStringContainsString(
            " * @var array<array-key, mixed> \$items\n",
            (string) file_get_contents($file),
        );

        // Render 3: homogeneous observation must not narrow the accumulated type.
        $blocker->update($file, ['items' => [new \stdClass()]]);
        $contents = (string) file_get_contents($file);
        $this->assertStringContainsString(" * @var array<array-key, mixed> \$items\n", $contents);
        $this->assertStringNotContainsString('list<', $contents);
    }

    public function testManualDocblocksWithoutMarkerAreLeftUntouched(): void
    {
        $original = "<?php\n\n/**\n * @var \\Kaly\\Tpl\\HtmlView \$v\n * @var array<string, int> \$counts\n */\n?>\nbody";
        $file = $this->views(['index.phtml' => $original]) . '/index.phtml';

        $changed = TemplateDocblocker::syncManaged()->update($file, ['counts' => [], 'extra' => 1]);

        $this->assertFalse($changed);
        $this->assertSame($original, file_get_contents($file));
    }

    /** @return iterable<string, array{string}> */
    public static function templateHeaders(): iterable
    {
        yield 'short echo' => ['<?= "hello" ?>'];
        yield 'inline PHP' => ['<?php echo "hello"; ?>'];
        yield 'strict types' => ['<?php declare(strict_types=1); echo "hello"; ?>'];
        yield 'empty PHP block' => ["<?php\n?>\nhello"];
        yield 'HTML first' => ['hello'];
    }

    #[DataProvider('templateHeaders')]
    public function testHeaderUpdatesPreserveRenderingAndAreIdempotent(string $template): void
    {
        $dir = $this->views(['index.phtml' => $template]);
        $file = $dir . '/index.phtml';
        $blocker = TemplateDocblocker::syncManaged();
        $engine = new ViewEngine($dir);

        $this->assertTrue($blocker->update($file, ['title' => null]));
        $this->assertSame('hello', (string) $engine->render('index'));
        $this->assertTrue($blocker->update($file, ['title' => 'hello']));
        $contents = file_get_contents($file);
        $this->assertSame('hello', (string) $engine->render('index'));
        $this->assertFalse($blocker->update($file, ['title' => 'hello']));
        $this->assertSame($contents, file_get_contents($file));
    }

    public function testDocblockRewriteRefreshesPreviouslyCachedCode(): void
    {
        $dir = $this->views(['index.phtml' => '<?php echo "before"; ?>']);
        $file = $dir . '/index.phtml';
        $engine = new ViewEngine($dir);

        $this->assertSame('before', (string) $engine->render('index'));
        file_put_contents($file, '<?php echo "after"; ?>');
        TemplateDocblocker::syncManaged()->update($file, []);

        $this->assertSame('after', (string) $engine->render('index'));
    }

    public function testBlogStyleTemplateChainDocumentsTypedClosuresPartialsAndOptionalLayoutData(): void
    {
        $dir = $this->views([
            'layouts/app.phtml' => '<title><?= $v->e($title ?? \'Default\') ?></title><?= $content ?>',
            'page.phtml' =>
                '<?php $v->layout(\'layouts/app\', $layoutData); ?><h1><?= $v->e($heading) ?></h1>'
                    . '<?= $v->each($posts, \'post\', as: \'post\') ?>',
            'post.phtml' =>
                '<h2><?= $v->e($post->title) ?></h2>' . '<a href="<?= $v->e($url($post->title)) ?>">read</a>',
        ]);
        $engine = (new ViewEngine($dir))->autoDocblock();
        $shared = ['url' => static fn(string $slug): string => '/' . $slug];
        $posts = [new BlogPost('Hello'), new BlogPost('World')];

        $html = (string) $engine->render(
            'page',
            [
                'heading' => 'Blog',
                'posts' => $posts,
                'layoutData' => ['title' => 'Home'],
            ],
            sharedData: $shared,
        );

        $this->assertStringContainsString('<title>Home</title>', $html);
        $this->assertStringContainsString('<h2>Hello</h2>', $html);

        $pageDoc = (string) file_get_contents($dir . '/page.phtml');
        $this->assertStringContainsString(' * @var list<\\' . BlogPost::class . "> \$posts\n", $pageDoc);

        $postDoc = (string) file_get_contents($dir . '/post.phtml');
        $this->assertStringContainsString(' * @var \\' . BlogPost::class . " \$post\n", $postDoc);
        $this->assertStringContainsString(" * @var int \$key\n", $postDoc);
        $this->assertStringContainsString(' * @var \Kaly\Tpl\Loop $loop' . "\n", $postDoc);
        $this->assertStringContainsString('$url', $postDoc);

        // Second render: the layout title is absent. Absence is not optionality, so
        // the accumulated `string` type is neither widened to nullable nor erased.
        (string) $engine->render(
            'page',
            [
                'heading' => 'Blog',
                'posts' => $posts,
                'layoutData' => [],
            ],
            sharedData: $shared,
        );

        $layoutDoc = (string) file_get_contents($dir . '/layouts/app.phtml');
        $this->assertStringContainsString(" * @var string \$title\n", $layoutDoc);

        // The partial stops using the shared capability: its stale annotation goes.
        $postFile = $dir . '/post.phtml';
        $stripped = preg_replace('#<a href=.*?</a>#s', '', (string) file_get_contents($postFile));
        file_put_contents($postFile, $stripped);

        (string) $engine->render(
            'page',
            [
                'heading' => 'Blog',
                'posts' => $posts,
                'layoutData' => [],
            ],
            sharedData: $shared,
        );

        $postDoc = (string) file_get_contents($postFile);
        $this->assertStringNotContainsString('@var callable(string): string $url', $postDoc);
        $this->assertStringContainsString(' * @var \\' . BlogPost::class . " \$post\n", $postDoc);
    }

    private function managed(string $varLines): string
    {
        $contents =
            "<?php\n\n/**\n * @kaly-template\n * @var \\Kaly\\Tpl\\HtmlView \$v\n" . $varLines . "\n */\n?>\nbody";

        return $this->views(['index.phtml' => $contents]) . '/index.phtml';
    }
}

final class BlogPost
{
    public function __construct(
        public readonly string $title,
    ) {}
}
