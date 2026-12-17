<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests;

use Kaly\Tpl\DocblockTypeInferrer;
use PHPUnit\Framework\TestCase;

final class DocblockTypeInferrerTest extends TestCase
{
    public function testClosureSignaturesIncludeParameterAndReturnTypes(): void
    {
        $url = fn(string $page, array $params = []): string => $page;

        $this->assertSame('callable(string, array=): string', (new DocblockTypeInferrer())->infer($url));
    }

    public function testClosureSignaturesSupportUntypedVariadicAndNullableTypes(): void
    {
        $inferrer = new DocblockTypeInferrer();

        $this->assertSame('callable(mixed): mixed', $inferrer->infer(fn($value) => $value));
        $this->assertSame('callable(string...): string', $inferrer->infer(
            fn(string ...$parts): string => implode('', $parts),
        ));
        $this->assertSame('callable(\\DateTimeImmutable|null): (string|null)', $inferrer->infer(
            fn(?\DateTimeImmutable $date): ?string => $date?->format('Y-m-d'),
        ));
    }

    public function testByReferenceClosuresFallBackToBroadCallable(): void
    {
        $this->assertSame('callable', (new DocblockTypeInferrer())->infer(fn(string &$value): string => $value));
    }

    public function testSelfTypesInAnonymousClassesFallBackToBroadCallable(): void
    {
        $object = new class {
            public function closure(): \Closure
            {
                return fn(self $value): self => $value;
            }
        };

        $this->assertSame('callable', (new DocblockTypeInferrer())->infer($object->closure()));
    }

    public function testInvokableObjectsKeepTheirClassName(): void
    {
        $this->assertSame('\\' . InvokableHelper::class, (new DocblockTypeInferrer())->infer(new InvokableHelper()));
    }

    public function testHomogeneousListsAreInferredWithTheirElementType(): void
    {
        $inferrer = new DocblockTypeInferrer();

        $this->assertSame('list<\\stdClass>', $inferrer->infer([new \stdClass(), new \stdClass()]));
        $this->assertSame('list<string>', $inferrer->infer(['a', 'b']));
        $this->assertSame('list<int>', $inferrer->infer([1, 2, 3]));
        $this->assertSame('list<array>', $inferrer->infer([['id' => 1], ['id' => 2]]));
    }

    public function testSmallStringKeyedArraysAreInferredAsShapes(): void
    {
        $inferrer = new DocblockTypeInferrer();

        $this->assertSame('array{home: \\stdClass}', $inferrer->infer(['home' => new \stdClass()]));
        $this->assertSame('array{a: string, b: string}', $inferrer->infer(['a' => 'x', 'b' => 'y']));
        $this->assertSame('array{title: string, count: int, active: bool, score: float, note: null}', $inferrer->infer([
            'title' => 'Hello',
            'count' => 3,
            'active' => true,
            'score' => 1.5,
            'note' => null,
        ]));
    }

    public function testAssociativeCollectionsOutsideTheShapeSubsetKeepTheirKeyType(): void
    {
        $inferrer = new DocblockTypeInferrer();

        $this->assertSame('array<string, string>', $inferrer->infer(['not-an-identifier' => 'x']));
        $this->assertSame('array<int, string>', $inferrer->infer([2 => 'x', 5 => 'y']));
        $this->assertSame('array<array-key, string>', $inferrer->infer(['a' => 'x', 1 => 'y']));
    }

    public function testNullableAndSmallUnionsOfElementsAreInferred(): void
    {
        $inferrer = new DocblockTypeInferrer();

        $this->assertSame('list<\\stdClass|null>', $inferrer->infer([new \stdClass(), null]));
        $this->assertSame('list<int|string>', $inferrer->infer([1, 'a', 2]));
    }

    public function testCallableMembersStaySeparateInCollectionUnions(): void
    {
        $this->assertSame('list<(callable(): string)|int>', (new DocblockTypeInferrer())->infer([
            static fn(): string => 'x',
            1,
        ]));
    }

    public function testEmptyCollectionsCarryNoElementInformation(): void
    {
        $this->assertSame('array', (new DocblockTypeInferrer())->infer([]));
    }

    public function testLargePaginatedCollectionsAreFullyInspected(): void
    {
        $inferrer = new DocblockTypeInferrer();

        // Every element is inspected (benchmarked at ~0.2 ms for 5,000 objects);
        // ordinary paginated collections must not fall back to plain `array`.
        $this->assertSame('list<\\stdClass>', $inferrer->infer(array_fill(0, 100, new \stdClass())));
        $this->assertSame('list<string>', $inferrer->infer(array_map(strval(...), range(1, 500))));
        $this->assertSame(
            'array<string, \\stdClass>',
            $inferrer->infer(array_combine(
                array_map(fn(int $i): string => 'k' . $i, range(1, 200)),
                array_fill(0, 200, new \stdClass()),
            )),
        );
    }

    public function testHeterogeneousCollectionsReportUnknownElements(): void
    {
        $inferrer = new DocblockTypeInferrer();

        $this->assertSame('list<\\stdClass|\\DateTimeImmutable>', $inferrer->infer([
            new \stdClass(),
            new \DateTimeImmutable(),
        ]));
        // More than 4 distinct element types: unknown, distinct from the empty array.
        $this->assertSame('array<array-key, mixed>', $inferrer->infer([1, 'a', 1.5, true, null]));
    }
}

final class InvokableHelper
{
    public function __invoke(string $value): string
    {
        return $value;
    }
}
