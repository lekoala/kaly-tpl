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
}

final class InvokableHelper
{
    public function __invoke(string $value): string
    {
        return $value;
    }
}
