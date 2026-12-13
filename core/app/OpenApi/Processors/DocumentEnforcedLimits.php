<?php

namespace App\OpenApi\Processors;

use Illuminate\Foundation\Http\FormRequest;
use OpenApi\Analysis;
use OpenApi\Annotations as OA;
use OpenApi\Undefined;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/**
 * Documents the `max:` limit each operation's form request enforces on a top-level field, as `maxLength` on a string
 * and `maximum` on a number, so a client that checks against the document does not send a value the engine refuses.
 * A bound the operation documents itself is kept as written. Rules that need the request they validate to be built
 * are skipped rather than guessed.
 */
class DocumentEnforcedLimits
{
    /** Rules whose `max:` counts kilobytes or items, not characters. */
    private const NOT_A_LENGTH = ['array', 'file', 'image', 'mimes', 'mimetypes', 'list'];

    private const NUMERIC = ['integer', 'numeric', 'decimal'];

    public function __invoke(Analysis $analysis): void
    {
        foreach ($analysis->getAnnotationsOfType(OA\Operation::class) as $operation) {
            $limits = self::limits($operation);

            if ($limits === []) {
                continue;
            }

            foreach (self::documentedFields($operation) as $name => $schema) {
                if (isset($limits[$name])) {
                    self::bound($schema, $limits[$name]);
                }
            }
        }
    }

    /**
     * @return array<string, array{max: int, numeric: bool}>
     */
    private static function limits(OA\Operation $operation): array
    {
        $request = self::formRequest($operation);

        if ($request === null) {
            return [];
        }

        try {
            $instance = new $request;
            $rules = method_exists($instance, 'rules') ? $instance->rules() : [];
        } catch (Throwable) {
            return [];
        }

        $limits = [];

        foreach ((array) $rules as $field => $rule) {
            if (! is_string($field) || str_contains($field, '.') || str_contains($field, '*')) {
                continue;
            }

            $tokens = array_values(array_filter(is_string($rule) ? explode('|', $rule) : (array) $rule, 'is_string'));
            $names = array_map(fn (string $token): string => strtolower(explode(':', $token, 2)[0]), $tokens);

            if (array_intersect($names, self::NOT_A_LENGTH) !== []) {
                continue;
            }

            foreach ($tokens as $token) {
                if (preg_match('/^max:(\d+)$/i', $token, $max) === 1) {
                    $limits[$field] = ['max' => (int) $max[1], 'numeric' => array_intersect($names, self::NUMERIC) !== []];
                }
            }
        }

        return $limits;
    }

    /** @return class-string<FormRequest>|null */
    private static function formRequest(OA\Operation $operation): ?string
    {
        $context = $operation->_context;
        $class = $context->fullyQualifiedName($context->class);
        $method = $context->method;

        if (! is_string($class) || ! is_string($method) || ! method_exists($class, $method)) {
            return null;
        }

        foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), FormRequest::class)) {
                return $type->getName();
            }
        }

        return null;
    }

    /**
     * The schema of every top-level field the operation documents: its body's properties and its query parameters.
     *
     * @return iterable<string, OA\Schema>
     */
    private static function documentedFields(OA\Operation $operation): iterable
    {
        if (! Undefined::isDefault($operation->requestBody) && is_array($operation->requestBody->content)) {
            foreach ($operation->requestBody->content as $media) {
                if (! $media instanceof OA\MediaType || Undefined::isDefault($media->schema) || Undefined::isDefault($media->schema->properties)) {
                    continue;
                }

                foreach ($media->schema->properties as $property) {
                    if (! Undefined::isDefault($property->property)) {
                        yield $property->property => $property;
                    }
                }
            }
        }

        foreach (Undefined::isDefault($operation->parameters) ? [] : $operation->parameters as $parameter) {
            if ($parameter->in === 'query' && ! Undefined::isDefault($parameter->name) && ! Undefined::isDefault($parameter->schema)) {
                yield $parameter->name => $parameter->schema;
            }
        }
    }

    /** @param array{max: int, numeric: bool} $limit */
    private static function bound(OA\Schema $schema, array $limit): void
    {
        $type = is_string($schema->type) ? $schema->type : null;

        if ($limit['numeric'] && in_array($type, ['integer', 'number'], true) && Undefined::isDefault($schema->maximum)) {
            $schema->maximum = $limit['max'];
        }

        if (! $limit['numeric'] && $type === 'string' && Undefined::isDefault($schema->maxLength)) {
            $schema->maxLength = $limit['max'];
        }
    }
}
