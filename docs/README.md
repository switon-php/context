# Context Package {#context-package}

Which fields on a shared service should start empty on the next request?
Put those fields on a typed context object. Keep dependencies and stable configuration
on the service. A reviewer can then see what must be isolated by reading one small class.

## Concept map {#concept-map}

| Term | Role in a page renderer |
| --- | --- |
| Owner | The shared `AssetList` service that widgets call. It implements `Switon\Core\ContextAware`. |
| Context | An `AssetListContext` holding the scripts collected for one page. |
| Manager | `Switon\Core\ContextManagerInterface` finds or creates the current state for that owner. |
| Scope | The lifetime in which calls on the same owner see the same state. The runtime controls when it ends. |

## Installation {#installation}

Requires PHP 8.3 or later.

```bash
composer require switon/context
```

## Quick Start {#quick-start}

Two widgets can register a script independently. The layout reads the combined list once.
The service declares its state type in exactly one place, the return type of `getContext()`.

```php
use Switon\Core\Attribute\Autowired;
use Switon\Core\ContextAware;
use Switon\Core\ContextManagerInterface;

final class AssetListContext
{
    /** @var array<array-key, string> */
    public array $scripts = [];
}

final class AssetList implements ContextAware
{
    #[Autowired] protected ContextManagerInterface $contextManager;

    public function getContext(): AssetListContext
    {
        return $this->contextManager->getContext($this);
    }

    public function add(string $url): void
    {
        $this->getContext()->scripts[$url] = $url;
    }

    /** @return list<string> */
    public function scripts(): array
    {
        return array_values($this->getContext()->scripts);
    }
}
```

### How can I check the boundary between pages? {#scope-resolution}

Run this after the classes above in a non-coroutine CLI process with Composer autoloading
and `switon/di` installed. The example plays the role of a host rendering two pages.
It keeps the same service and resets the manager between pages.

```php
$container = new Switon\Di\Container();
(new Switon\Di\ServiceProvider())->register($container);
(new Switon\Context\ServiceProvider())->register($container);

$assets = $container->make(AssetList::class);
$manager = $container->get(Switon\Core\ContextManagerInterface::class);

try {
    $assets->add('/charts.js');
    $assets->add('/charts.js');
    $assets->add('/map.js');
    var_dump($assets->scripts()); // ['/charts.js', '/map.js']
} finally {
    $manager->reset();
}

var_dump($assets->scripts()); // []
```

In application code, inject the same shared owner into each consumer. Calling `make()`
separately for each widget would give each widget its own list.

## How does the manager choose the state class? {#context-class-rules}

The manager reads the return type of the owner's `getContext()` method. It constructs
that class directly, so the class must be loadable, concrete and callable with no arguments.
Use property defaults for initial values. The `Context` suffix is a naming convention.
There is no separate binding for `AssetListContext`.

## Which interface should I inject? {#configuration}

The package declares `Switon\Context\ServiceProvider` for discovery. It binds the Core
contract used by services to the package interface used by runtime adapters. There is
no package configuration block. The standalone example registers the provider explicitly.

## What separates requests across runtimes? {#keep-in-mind}

`AssetList` always calls `getContext($this)` on the manager. The manager selects
storage for the current execution and uses the owner’s object ID to find the list.

| Runtime | Where the list lives | What separates pages |
| --- | --- | --- |
| PHP-FPM | In the manager created during the PHP request. | PHP releases request state at shutdown, even when the same worker handles the next request. |
| Sequential worker with coroutine mode off | In the long-lived manager. | The host calls `reset()` between jobs, including after failures. |
| Swoole with a separate request coroutine per page | In the current request coroutine’s storage. | Each request has its own storage, so two pages can be in progress at once. |

With coroutine mode enabled, code running outside an active coroutine uses a separate
fallback cache. It survives `reset()`. Collect page data inside the request handler.

## Should child coroutines share the list? {#child-scope}

By default a child can reuse its direct parent's list. To give every child its own list,
implement `Switon\Core\ContextIsolated` on `AssetListContext`. The same child still reuses
its list on subsequent calls. See [how first access determines sharing](design.md#child-lookup).

For WebSocket state that should survive across messages, the HTTP adapter recognizes
`Switon\Core\ContextConnScoped` on the context class. Its [connection lifetime](faq.md#connection-state)
is separate from child coroutine isolation.

## Next {#next}

- [What if two pages overlap?](design.md#overlapping-requests)
- [Where should a value live?](design.md#core-problem)
- [Why is the list empty or stale?](faq.md#reset-contexts)
- [How does DI create an owner?](https://github.com/switon-php/di/blob/main/docs/README.md#shared-versus-fresh)
