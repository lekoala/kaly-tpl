<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests;

use Kaly\Tpl\DocblockTypeMerger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocblockTypeMergerTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function types(): iterable
    {
        yield 'nullable value' => ['?string', 'string', '?string'];
        yield 'nullable null' => ['?string', 'null', '?string'];
        yield 'nullable widening' => ['?string', 'int', '?string|int'];
        yield 'scalar integer' => ['scalar', 'int', 'scalar'];
        yield 'scalar string' => ['scalar', 'string', 'scalar'];
        yield 'scalar float' => ['scalar', 'float', 'scalar'];
        yield 'scalar boolean' => ['scalar', 'bool', 'scalar'];
        yield 'numeric integer' => ['numeric', 'int', 'numeric'];
        yield 'numeric float' => ['numeric', 'float', 'numeric'];
        yield 'numeric string may not be numeric' => ['numeric', 'string', 'numeric|string'];
        yield 'array key integer' => ['array-key', 'int', 'array-key'];
        yield 'array key string' => ['array-key', 'string', 'array-key'];
        yield 'object class' => ['object', '\\stdClass', 'object'];
        yield 'nullable object' => ['?object', '\\stdClass', '?object'];
        yield 'parenthesized intersection' => ['(\\Foo&\\Bar)|null', '\\Foo', '(\\Foo&\\Bar)|null'];
        yield 'parenthesized generic' => ['(list<string>)', 'array', '(list<string>)'];
        yield 'parenthesized union' => ['(string|int)', 'int', '(string|int)'];
        yield 'distinct parenthesized members' => ['(\\Foo)&(\\Bar)', '\\Bar', '(\\Foo)&(\\Bar)'];
        yield 'unrelated class' => ['(\\Foo&\\Bar)|null', '\\Baz', '(\\Foo&\\Bar)|null|\\Baz'];
        yield 'short names are ambiguous' => ['User', '\\App\\User', 'User|\\App\\User'];
        yield 'supertype prefix is not a supertype' => ['scalarish', 'int', 'scalarish|int'];
        yield 'written callable covers inferred callable' => [
            'callable(string, array<string,mixed>=): string',
            'callable(string, array=): string',
            'callable(string, array<string,mixed>=): string',
        ];
        yield 'reflected callable replaces closure class' => [
            '\\Closure',
            'callable(string): string',
            'callable(string): string',
        ];
        yield 'reflected callable replaces broad callable' => [
            'callable',
            'callable(string): string',
            'callable(string): string',
        ];
        yield 'reflected callable replaces broad callable in union' => [
            'callable|null',
            'callable(string): string',
            'null|(callable(string): string)',
        ];
        yield 'reflected callable replaces nullable broad callable' => [
            '?callable',
            'callable(string): string',
            'null|(callable(string): string)',
        ];
        yield 'reflected callable replaces parenthesized broad callable' => [
            '(callable)',
            'callable(string): string',
            'callable(string): string',
        ];
        yield 'incompatible callable observations accumulate' => [
            'callable(string): string',
            'callable(int): int',
            '(callable(string): string)|(callable(int): int)',
        ];
        yield 'parenthesized incompatible callable observations accumulate' => [
            '(callable(string): string)|(callable(int): int)',
            'callable(float): float',
            '(callable(string): string)|(callable(int): int)|(callable(float): float)',
        ];
        yield 'omitting an optional observed parameter is a compatible narrowing' => [
            'callable(string): string',
            'callable(string, array=): string',
            'callable(string): string',
        ];
        yield 'an optional written parameter cannot cover a required observed one' => [
            'callable(string, array=): string',
            'callable(string, array): string',
            '(callable(string, array=): string)|(callable(string, array): string)',
        ];
        yield 'unsupported callable syntax stays grouped in union' => [
            'callable(string $x): string',
            'callable(int): int',
            '(callable(string $x): string)|(callable(int): int)',
        ];
        yield 'unrelated callable and object widen' => [
            'callable(string): string',
            '\\stdClass',
            '(callable(string): string)|\\stdClass',
        ];
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function collectionTypes(): iterable
    {
        yield 'empty array observation does not erase a list' => ['list<\\stdClass>', 'array', 'list<\\stdClass>'];
        yield 'a list does not cover an arbitrary int-keyed array' => [
            'list<\\stdClass>',
            'array<int, \\stdClass>',
            'list<\\stdClass>|array<int, \\stdClass>',
        ];
        yield 'an int-keyed written type covers a list observation' => [
            'array<int, \\stdClass>',
            'list<\\stdClass>',
            'array<int, \\stdClass>',
        ];
        yield 'T[] does not cover a string-keyed array' => [
            'string[]',
            'array<string, string>',
            'string[]|array<string, string>',
        ];
        yield 'T[] covers a list observation' => ['string[]', 'list<string>', 'string[]'];
        yield 'a compatible string-keyed shape covers a string-keyed array' => [
            'array{title: string}',
            'array<string, string>',
            'array{title: string}',
        ];
        yield 'a nested compatible shape covers a nested array observation' => [
            'array{author: array{name: string}}',
            'array<string, array<string, string>>',
            'array{author: array{name: string}}',
        ];
        yield 'an incompatible shape value still widens' => [
            'array{title: int}',
            'array<string, string>',
            'array{title: int}|array<string, string>',
        ];
        yield 'a keyed list shape covers a list observation' => [
            'array{0: string, 1?: string}',
            'list<string>',
            'array{0: string, 1?: string}',
        ];
        yield 'a string-keyed shape does not cover a list observation' => [
            'array{title: string}',
            'list<string>',
            'array{title: string}|list<string>',
        ];
        yield 'unknown elements widen a refined list and persist' => [
            'list<\\stdClass>',
            'array<array-key, mixed>',
            'array<array-key, mixed>',
        ];
        yield 'unknown elements keep non-collection members' => [
            'list<\\stdClass>|null',
            'array<array-key, mixed>',
            'array<array-key, mixed>|null',
        ];
        yield 'unknown elements are covered by a plain iterable' => [
            'iterable',
            'array<array-key, mixed>',
            'iterable',
        ];
        yield 'unknown elements without prior type stay unknown' => [
            'string',
            'array<array-key, mixed>',
            'array<array-key, mixed>|string',
        ];
        yield 'persisted unknown elements are not narrowed by a later list' => [
            'array<array-key, mixed>',
            'list<\\stdClass>',
            'array<array-key, mixed>',
        ];
        yield 'persisted unknown elements survive an empty observation' => [
            'array<array-key, mixed>',
            'array',
            'array<array-key, mixed>',
        ];
    }

    #[DataProvider('types')]
    public function testWrittenTypesCoverOnlyCompatibleObservations(
        string $written,
        string $observed,
        string $expected,
    ): void {
        $merger = new DocblockTypeMerger();
        $merged = $merger->merge($written, $observed);

        $this->assertSame($expected, $merged);
        $this->assertSame($expected, $merger->merge($merged, $observed));
    }

    #[DataProvider('collectionTypes')]
    public function testCollectionWrittenTypesCoverOnlyCompatibleObservations(
        string $written,
        string $observed,
        string $expected,
    ): void {
        $merger = new DocblockTypeMerger();
        $merged = $merger->merge($written, $observed);

        $this->assertSame($expected, $merged);
        $this->assertSame($expected, $merger->merge($merged, $observed));
    }
}
