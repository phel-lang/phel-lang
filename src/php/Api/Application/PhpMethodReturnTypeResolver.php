<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Transfer\PhpInteropType;
use phpDocumentor\Reflection\Fqsen;
use phpDocumentor\Reflection\TypeResolver;
use phpDocumentor\Reflection\Types\ContextFactory;
use phpDocumentor\Reflection\Types\Object_;
use phpDocumentor\Reflection\Types\Parent_;
use phpDocumentor\Reflection\Types\Self_;
use phpDocumentor\Reflection\Types\Static_;
use phpDocumentor\Reflection\Types\This;
use PHPStan\PhpDocParser\Ast\PhpDoc\ReturnTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ThisTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

use function count;
use function in_array;
use function ltrim;

/**
 * @internal
 */
final class PhpMethodReturnTypeResolver
{
    public function resolve(string $class, string $method, bool $isComposite): string
    {
        $result = PhpInteropType::fromName('');
        foreach (PhpInteropType::fromName($class)->objectAlternatives() as $classes) {
            $alternative = null;
            foreach ($classes as $name) {
                $reflection = PhpClassReflection::find($name);
                if (!$reflection instanceof ReflectionClass || !$reflection->hasMethod($method)) {
                    continue;
                }

                $reflectedMethod = $reflection->getMethod($method);
                if ($isComposite && (!$reflectedMethod->isPublic() || $reflectedMethod->isStatic())) {
                    continue;
                }

                $native = $reflectedMethod->getReturnType() ?? $reflectedMethod->getTentativeReturnType();
                $type = $native instanceof ReflectionType
                    ? $this->nativeReturnType($native, $reflection)
                    : PhpInteropType::fromName($this->phpDocReturnClass($reflectedMethod, $reflection));
                if ($type->alternatives === []) {
                    return '';
                }

                $alternative = $alternative instanceof PhpInteropType ? $alternative->intersect($type) : $type;
            }

            if ($alternative instanceof PhpInteropType) {
                $result = $result->union($alternative);
            }
        }

        foreach ($result->objectAlternatives() as $classes) {
            if (array_any($classes, static fn(string $name): bool => PhpClassReflection::find($name) instanceof ReflectionClass)) {
                return $result->name();
            }
        }

        return '';
    }

    /**
     * @param ReflectionClass<object> $receiver
     */
    private function phpDocReturnClass(ReflectionMethod $method, ReflectionClass $receiver): string
    {
        $comment = $method->getDocComment();
        if ($comment === false) {
            return '';
        }

        try {
            $context = new ContextFactory()->createFromReflector($method);
            $config = new ParserConfig([]);
            $constants = new ConstExprParser($config);
            $parser = new PhpDocParser($config, new TypeParser($config, $constants), $constants);
            $returns = $parser->parse(new TokenIterator(new Lexer($config)->tokenize($comment)))->getTagsByName('@return');
            if (count($returns) !== 1) {
                return '';
            }

            $return = array_first($returns)->value;
            if (!$return instanceof ReturnTagValueNode || (!$return->type instanceof IdentifierTypeNode && !$return->type instanceof ThisTypeNode)) {
                return '';
            }

            $type = new TypeResolver()->resolve((string) $return->type, $context);
            if ($type instanceof Self_ || $type instanceof Static_ || $type instanceof This || $type instanceof Parent_) {
                return $this->namedReturnClass((string) $type, $receiver);
            }

            if ($type instanceof Object_ && $type::class === Object_::class && $type->getFqsen() instanceof Fqsen) {
                return $this->namedReturnClass((string) $type->getFqsen(), $method->getDeclaringClass());
            }
        } catch (Throwable) {
            return '';
        }

        return '';
    }

    /**
     * @param ReflectionClass<object> $declaring
     */
    private function nativeReturnType(ReflectionType $type, ReflectionClass $declaring): PhpInteropType
    {
        if ($type instanceof ReflectionNamedType) {
            $name = $this->namedReturnClass($type->getName(), $declaring);
            $result = PhpInteropType::fromName($name === '' ? $type->getName() : $name);

            return $type->allowsNull() && $type->getName() !== 'null'
                ? $result->union(PhpInteropType::fromName('null'))
                : $result;
        }

        $result = null;
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                $next = $this->nativeReturnType($member, $declaring);
                if (!$result instanceof PhpInteropType) {
                    $result = $next;
                    continue;
                }

                $result = $type instanceof ReflectionUnionType ? $result->union($next) : $result->intersect($next);
            }
        }

        return $result ?? PhpInteropType::fromName('');
    }

    /**
     * @param ReflectionClass<object> $declaring
     */
    private function namedReturnClass(string $name, ReflectionClass $declaring): string
    {
        if (in_array($name, ['self', 'static', '$this'], true)) {
            return $declaring->getName();
        }

        if ($name === 'parent') {
            $parent = $declaring->getParentClass();

            return $parent === false ? '' : $parent->getName();
        }

        return PhpClassReflection::find($name) instanceof ReflectionClass ? ltrim($name, '\\') : '';
    }
}
