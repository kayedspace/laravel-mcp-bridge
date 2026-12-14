<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Schema\ParameterSchema;
use ReflectionFunctionAbstract;

/**
 * The records and users a signature asks for, resolved from one call, for
 * the job and action executors alike.
 *
 * A class of its own because the two executors resolved these differently,
 * and the difference was the bug: a job turned the caller's id back into a
 * user with `findOrFail()` on whatever class it declared, which is someone
 * else when two user models share ids, and an action resolved nothing, so the
 * container built a blank model for a record the agent never named.
 */
class SignatureRecords
{
    /**
     * Every model and user parameter of the signature, by name, so none is
     * left for the container to build blank.
     *
     * A user the definition fills from the caller is the caller itself,
     * refused when it is not the declared type. Any other model comes from
     * the key the agent sent, never from a value the call filled in: a
     * missing required one is a validation error, a nullable one is null.
     *
     * @return array<string, object|null>
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function resolve(?ReflectionFunctionAbstract $function, ParameterSchema $schema, ToolCall $call): array
    {
        $records = [];
        $missing = [];

        foreach ($function?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            $user = $schema->users[$name] ?? null;
            $model = $schema->models[$name] ?? null;
            $field = $call->definition->input->get($name);

            if ($user !== null && ($user === Authenticatable::class || $field?->filledFrom === 'auth')) {
                if (! $call->actor instanceof $user) {
                    throw new AuthorizationException(sprintf(
                        'This tool acts as a [%s], and the caller is a [%s].',
                        class_basename($user),
                        class_basename($call->actor),
                    ));
                }

                $records[$name] = $call->actor;

                continue;
            }

            if ($model === null) {
                continue;
            }

            // A hidden field is not the agent's to fill, and no other value
            // stands in for a record: the actor's id is not a key of this
            // model.
            $key = $field === null || $field->hidden ? null : $call->argument($name);

            if ($key === null) {
                if ($parameter->allowsNull()) {
                    $records[$name] = null;
                } else {
                    $missing[$name] = ["The {$name} field is required."];
                }

                continue;
            }

            $records[$name] = $model::query()->findOrFail(is_scalar($key) ? $key : 0);
        }

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }

        return $records;
    }
}
