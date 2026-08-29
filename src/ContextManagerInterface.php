<?php

declare(strict_types=1);

namespace Switon\Context;

use Switon\Core\Attribute\AiEntry;
use Switon\Core\ContextAware;

/**
 * Expose type discovery and direct construction to runtime adapters and tests.
 *
 * Guidance: Inject {@see \Switon\Core\ContextManagerInterface} in application services.
 * Use this extended contract to inspect a context type or create a detached instance.
 *
 * Road-signs:
 * - application state and sequential job cleanup: Core ContextManagerInterface
 * - owner return type: ContextAware
 * - independent child state: ContextIsolated
 *
 * @see \Switon\Core\ContextAware
 * @see \Switon\Core\ContextIsolated
 * @see \Switon\Context\ContextManager
 * @see \Switon\Context\ServiceProvider
 */
#[AiEntry('context-manager', 'request-scope', 'coroutine-context', 'context-isolation')]
interface ContextManagerInterface extends \Switon\Core\ContextManagerInterface
{
    /**
     * Resolves context type from component <code>getContext()</code> return type.
     *
     * The declared return type must be one loadable named type. Concrete instantiability is validated in <code>createContext()</code>.
     *
     * @return class-string
     *
     * @throws Exception\ContextException If the declaration cannot identify one loadable type.
     */
    public function findContext(ContextAware $object): string;

    /**
     * Create a detached state object without replacing the active entry.
     *
     * The resolved context must be an instantiable concrete class and must
     * not require constructor arguments.
     *
     * @throws Exception\ContextException If the declared type cannot be constructed directly.
     */
    public function createContext(ContextAware $object): object;
}
