# Context FAQ {#context-faq}

### Why is the layout missing scripts that a widget added? {#owner-bound-state}

Check that both consumers received the same service instance. Compare the owners
with `===`. Two live owners have separate lists even when both declare the same
context class. Also check that the owner delegates to
`$this->contextManager->getContext($this)`. Returning `new AssetListContext()`
directly gives every call an empty list.

### Why does the next job still see the previous list? {#reset-contexts}

In a non-coroutine loop, call `reset()` on the same manager in the host's
`finally` block. This drops the cached state for **all** owners on that manager.
Any references you kept still point to the old objects. Check for a context saved
on a shared service or captured by a long-lived callback.

The reset leaves active coroutine storage and the fallback storage used outside
a coroutine in coroutine mode intact. See the [two-page example](README.md#scope-resolution).

### Why does a valid PHP return type raise `ContextException`? {#context-return-type}

The manager needs enough information to construct one object. A return type of
`object`, `mixed` or a union cannot select a class. An interface or abstract class
can pass `findContext()` but fail at `createContext()`. A required constructor
argument also prevents direct construction. Declare a concrete class with defaults.

### Why did my newly created context have no effect? {#create-context}

`createContext()` returns a separate object and leaves the active entry unchanged.
Use the owner's `getContext()` to update the state its other methods will read.

### Why does a WebSocket message see state from open? {#connection-state}

The Swoole HTTP adapter uses `WsConnState` to save contexts implementing
`Switon\Core\ContextConnScoped` and restore them for later callbacks on the same
connection. The default manager does not handle connection events. The marker has no
effect on an ordinary HTTP request.

## See also {#see-also}

- [Choose the appropriate manager interface](README.md#configuration)
- [Decide where a field belongs](design.md#core-problem)
