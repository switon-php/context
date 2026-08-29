<?php

declare(strict_types=1);

namespace Switon\Context;

use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Switon\Context\Event\ChildContextCreated;
use Switon\Context\Event\ChildContextInherited;
use Switon\Context\Event\ChildContextPropagated;
use Switon\Context\Exception\ContextException;
use Switon\Core\Attribute\Autowired;
use Switon\Core\ContextAware;
use Switon\Core\ContextIsolated;
use Switon\Core\Lazy;
use Switon\Core\Runtime;
use Swoole\Coroutine;

use function spl_object_id;

/**
 * Resolve typed state for a shared service in the current runtime scope.
 *
 * The owner class determines the state type. The live owner instance identifies
 * the state within a scope. Keep the owner alive while its object ID is in use.
 *
 * Guidance: Resolve state inside service methods. Saving it on a shared owner
 * keeps the previous scope alive across a reset.
 *
 * Type discovery reads the return type without calling the owner. Detached
 * construction bypasses DI. Active state is created on first access.
 *
 * Road-signs:
 * - child-local state: ContextIsolated
 * - parent reuse or first write: ChildContextInherited / ChildContextPropagated
 * - fresh isolated state: ChildContextCreated
 * - WebSocket connection snapshots: WsConnState
 *
 * @see \Switon\Http\Server\Adapter\WsConnState
 * @see \Switon\Core\ContextAware
 * @see \Switon\Core\ContextManagerInterface
 * @see \Switon\Context\ServiceProvider
 * @see \Switon\Core\ContextIsolated
 */
class ContextManager implements ContextManagerInterface
{
    #[Autowired] protected EventDispatcherInterface|Lazy $eventDispatcher;

    /** @var array<class-string, class-string> Context class cache (component class => context class). */
    protected array $classes = [];
    /** @var array<int, object> Non-coroutine context cache by owner object ID. */
    protected array $contexts = [];
    /** @var array<int, object> Root fallback cache when coroutine mode is enabled without current coroutine context. */
    protected array $roots = [];

    /**
     * Resolves context class from <code>getContext()</code> return type.
     *
     * The declared return type must be one loadable named type. Concrete
     * instantiability is validated later in <code>createContext()</code>.
     *
     * @return class-string
     *
     * @throws ContextException When the return type is builtin or not one loadable named type.
     */
    public function findContext(ContextAware $object): string
    {
        $class = $object::class;
        if (($context = $this->classes[$class] ?? null) === null) {
            $method = new ReflectionMethod($object, 'getContext');
            $returnType = $method->getReturnType();

            if (!$returnType instanceof ReflectionNamedType) {
                ContextException::raise(
                    '{class}::getContext() must declare a single context class return type, got "{type}"',
                    ['class' => $class, 'type' => (string)$returnType]
                );
            }

            if ($returnType->isBuiltin()) {
                ContextException::raise(
                    '{class}::getContext() must return a context class, got builtin type "{type}"',
                    ['class' => $class, 'type' => $returnType->getName()]
                );
            }

            $context = $returnType->getName();
            if (!class_exists($context) && !interface_exists($context)) {
                ContextException::raise(
                    '{class}::getContext() must return a loadable context class, got "{type}"',
                    ['class' => $class, 'type' => $context]
                );
            }

            $context = $this->classes[$class] = $context;
        }

        return $context;
    }

    /**
     * Creates a new context instance for the given component.
     *
     * The resolved context must be an instantiable concrete class, not an
     * interface or abstract class, and it must not require constructor arguments.
     *
     * @throws ContextException When the resolved context cannot be instantiated directly.
     */
    public function createContext(ContextAware $object): object
    {
        $context = $this->findContext($object);
        $reflection = new ReflectionClass($context);

        if (!$reflection->isInstantiable()) {
            ContextException::raise(
                '{class}::getContext() must return an instantiable context class, got "{type}"',
                ['class' => $object::class, 'type' => $context]
            );
        }

        $constructor = $reflection->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            ContextException::raise(
                '{class}::getContext() must return a context class that can be created without constructor arguments, got "{type}"',
                ['class' => $object::class, 'type' => $context]
            );
        }

        return $reflection->newInstance();
    }

    /**
     * Return the current state for this owner, creating it on first access.
     *
     * A child shares its live parent's state unless the context implements `ContextIsolated`.
     * If the parent has no entry, the child creates one and fills empty ancestor slots
     * up to the first existing entry. A child whose parent has exited creates local state.
     *
     * Without coroutine storage, coroutine mode uses a separate root cache.
     *
     * @param int $cid Internal coroutine ID (0 = current coroutine)
     *
     * @throws ContextException
     */
    public function getContext(ContextAware $object, int $cid = 0): mixed
    {
        $id = spl_object_id($object);
        if (!Runtime::isCoroutineEnabled()) {
            return $this->contexts[$id] ??= $this->createContext($object);
        }

        $storage = Coroutine::getContext($cid);
        if ($storage === null) {
            return $this->roots[$id] ??= $this->createContext($object);
        }
        if (isset($storage[$id])) {
            return $storage[$id];
        }

        $parentCid = Coroutine::getPcid($cid);
        if (!is_int($parentCid) || $parentCid === -1) {
            return $storage[$id] = $this->createContext($object);
        }

        $childCid = $cid === 0 ? Coroutine::getCid() : $cid;
        if (is_subclass_of($this->findContext($object), ContextIsolated::class)) {
            $context = $storage[$id] = $this->createContext($object);
            $this->eventDispatcher->dispatch(new ChildContextCreated($this, $object::class, $context::class, $childCid, $parentCid));
            return $context;
        }

        // A child may outlive its parent. Only a live direct parent can share state.
        $parent = Coroutine::getContext($parentCid);
        if ($parent === null) {
            return $storage[$id] = $this->createContext($object);
        }
        if (isset($parent[$id])) {
            $context = $storage[$id] = $parent[$id];
            $this->eventDispatcher->dispatch(new ChildContextInherited($this, $object::class, $context::class, $childCid, $parentCid));
            return $context;
        }

        $context = $storage[$id] = $this->createContext($object);
        $parent[$id] = $context;
        $this->eventDispatcher->dispatch(new ChildContextPropagated($this, $object::class, $context::class, $childCid, $parentCid));

        // Fill empty ancestor slots without replacing an existing branch's state.
        $ancestorCid = $parentCid;
        while (true) {
            $pid = Coroutine::getPcid($ancestorCid);
            if (!is_int($pid) || $pid === -1) {
                break;
            }
            $ancestor = Coroutine::getContext($pid);
            if ($ancestor === null || isset($ancestor[$id])) {
                break;
            }
            $ancestor[$id] = $context;
            $ancestorCid = $pid;
        }

        return $context;
    }

    /**
     * Drop all owners' non-coroutine entries at a host-managed boundary.
     *
     * Existing references, cached type information and root fallback entries survive.
     */
    public function reset(): void
    {
        $this->contexts = [];
    }
}
