<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Validation;

use Illuminate\Http\Request;
use Illuminate\Validation\Factory as ValidatorFactory;
use Illuminate\Validation\Validator;
use ReflectionClass;
use ReflectionMethod;
use Splitstack\Siphon\Attributes\ValidateSpec;
use Splitstack\Siphon\Contracts\SpecDefinition;
use Throwable;

/**
 * Extended validation factory that intercepts make() calls and — when the
 * current controller action or FormRequest class carries a #[ValidateSpec]
 * attribute — merges the spec's request rules with the caller's own rules.
 *
 * Spec rules win on conflict (array_merge order: base rules first, spec rules
 * second so spec keys overwrite).
 *
 * Registered in SiphonServiceProvider by replacing the 'validator' binding.
 *
 * The resolver is only active for inbound HTTP contexts (when a Request is
 * available from the container).  In all other contexts it falls through to
 * the standard Laravel Validator.
 */
class SpecValidatorFactory extends ValidatorFactory
{
    /**
     * Create a new Validator instance, merging spec rules when applicable.
     */
    public function make(
        array  $data,
        array  $rules,
        array  $messages = [],
        array  $customAttributes = [],
    ): Validator {
        $specRules = $this->resolveSpecRules();

        if (! empty($specRules)) {
            // Spec wins on conflict: spec rules keyed last in the merge
            $rules    = array_merge($rules, $specRules['rules'] ?? []);
            $messages = array_merge($messages, $specRules['messages'] ?? []);
        }

        return parent::make($data, $rules, $messages, $customAttributes);
    }

    // =========================================================================

    /**
     * Walk the call stack to find a FormRequest or controller method
     * that carries #[ValidateSpec], then load the matching endpoint rules.
     *
     * Returns ['rules' => [...], 'messages' => [...]] or null.
     */
    private function resolveSpecRules(): ?array
    {
        // Attempt 1: active FormRequest class in the container
        try {
            /** @var Request $request */
            $request = app('request');

            if ($request && method_exists($request, 'route') && $request->route()) {
                $action = $request->route()->getAction();

                // FormRequest: check if the bound FormRequest class has the attribute
                if ($formRequestClass = $this->detectFormRequestClass($action)) {
                    $result = $this->extractFromClass($formRequestClass, $request);
                    if ($result !== null) return $result;
                }

                // Controller method: check the controller action
                if (isset($action['controller'])) {
                    $result = $this->extractFromControllerAction($action['controller'], $request);
                    if ($result !== null) return $result;
                }
            }
        } catch (Throwable) {
            // If anything blows up (no container, no route, etc.) just fall through
        }

        return null;
    }

    private function detectFormRequestClass(array $routeAction): ?string
    {
        // Laravel binds FormRequests as the controller method's parameter types —
        // we need to reflect the controller to find them
        if (! isset($routeAction['controller'])) {
            return null;
        }

        [$class, $method] = explode('@', $routeAction['controller'] . '@__invoke');

        if (! class_exists($class)) {
            return null;
        }

        try {
            $ref = new ReflectionMethod($class, $method);
        } catch (Throwable) {
            return null;
        }

        foreach ($ref->getParameters() as $param) {
            $type = $param->getType();
            if ($type && ! $type->isBuiltin()) {
                $typeName = $type->getName();
                if (class_exists($typeName) && is_a($typeName, \Illuminate\Foundation\Http\FormRequest::class, true)) {
                    return $typeName;
                }
            }
        }

        return null;
    }

    private function extractFromClass(string $className, Request $request): ?array
    {
        try {
            $ref        = new ReflectionClass($className);
            $attributes = $ref->getAttributes(ValidateSpec::class);

            if (empty($attributes)) {
                return null;
            }

            /** @var ValidateSpec $attr */
            $attr = $attributes[0]->newInstance();
            return $this->loadEndpointRules($attr, $request, 'request');
        } catch (Throwable) {
            return null;
        }
    }

    private function extractFromControllerAction(string $action, Request $request): ?array
    {
        [$class, $method] = array_pad(explode('@', $action), 2, '__invoke');

        if (! class_exists($class)) {
            return null;
        }

        try {
            // Check method-level attribute first, then class-level
            $ref            = new ReflectionMethod($class, $method);
            $methodAttrs    = $ref->getAttributes(ValidateSpec::class);

            if (! empty($methodAttrs)) {
                /** @var ValidateSpec $attr */
                $attr = $methodAttrs[0]->newInstance();
                return $this->loadEndpointRules($attr, $request, 'request');
            }

            $classRef   = new ReflectionClass($class);
            $classAttrs = $classRef->getAttributes(ValidateSpec::class);

            if (! empty($classAttrs)) {
                /** @var ValidateSpec $attr */
                $attr = $classAttrs[0]->newInstance();
                return $this->loadEndpointRules($attr, $request, 'request');
            }
        } catch (Throwable) {
            // reflection failed — fall through
        }

        return null;
    }

    /**
     * Load the spec definition and return the matching endpoint's rules.
     *
     * @param  string $rulesKey  'request' for inbound, 'rules' for outbound response
     */
    private function loadEndpointRules(ValidateSpec $attr, Request $request, string $rulesKey): ?array
    {
        try {
            $definition = SpecDefinition::loadFromFile($attr->definitionPath);
        } catch (Throwable $e) {
            // Log but don't hard-fail — the caller's own rules still apply
            logger()->warning('Siphon: could not load definition file', [
                'path'  => $attr->definitionPath,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        // Resolve endpoint key: explicit or inferred from current route
        if ($attr->endpoint !== null) {
            $def = $definition->endpoint(
                strtoupper(explode(' ', $attr->endpoint)[0]),
                explode(' ', $attr->endpoint, 2)[1] ?? '/',
            );
        } else {
            $def = $definition->matchEndpoint(
                $request->method(),
                '/' . ltrim($request->path(), '/'),
            );
        }

        if ($def === null) {
            logger()->warning('Siphon: no matching endpoint definition found', [
                'method' => $request->method(),
                'path'   => $request->path(),
                'file'   => $attr->definitionPath,
            ]);
            return null;
        }

        $rules = $rulesKey === 'request' ? $def->request : $def->rules;

        if (empty($rules)) {
            return null;
        }

        return [
            'rules'    => $rules,
            'messages' => $def->messages,
        ];
    }
}
