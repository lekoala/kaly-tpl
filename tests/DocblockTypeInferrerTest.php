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

    public function testAssociativeCollectionsAreInferredWithTheirKeyType(): void
    {
        $inferrer = new DocblockTypeInferrer();

        $this->assertSame('array<string, \\stdClass>', $inferrer->infer(['home' => new \stdClass()]));
        $this->assertSame('array<string, string>', $inferrer->infer(['a' => 'x', 'b' => 'y']));
        $this->assertSame('array<int, string>', $inferrer->infer([2 => 'x', 5 => 'y']));
        $this->assertSame('array<array-key, string>', $inferrer->infer(['a' => 'x', 1 => 'y']));
    }

    public function testNullableAndSmallUnionsOfElementsAreInferred(): void
    {
        $inferrer = new DocblockTypeInferrer();

        $this->assertSame('list<\\stdClass|null>', $inferrer->infer([new \stdClass(), null]));
        $this->assertSame('list<int|string>', $inferrer->infer([1, 'a', 2]));
    }

    public function testEmptyAndOversizedCollectionsStayConservative(): void
    {
        $inferrer = new DocblockTypeInferrer();

        $this->assertSame('array', $inferrer->infer([]));
        // Beyond the inspection bound the type must not be guessed from a prefix.
        $this->assertSame('array', $inferrer->infer(array_fill(0, 21, new \stdClass())));
        $this->assertSame('list<\\stdClass|\\DateTimeImmutable>', $inferrer->infer([
            new \stdClass(),
            new \DateTimeImmutable(),
        ]));
        $this->assertSame('array', $inferrer->infer([1, 'a', 1.5, true, null]));
    }
}

final class InvokableHelper
{
    public function __invoke(string $value): string
    {
        return $value;
    }
}
