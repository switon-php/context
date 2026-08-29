# Switon Context Package

[![CI](https://img.shields.io/github/actions/workflow/status/switon-php/context/ci.yml?branch=main&label=CI)](https://github.com/switon-php/context/actions/workflows/ci.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4)](https://www.php.net/)

Two widgets ask for the same script. The page should include it once, and the next page
should start with an empty list. How do you keep the same service for both pages?

Switon Context lets a shared service own a typed state object for the current scope.
The service keeps its dependencies. Its methods read and write the current list through
`getContext()`. The declared return type tells the manager which class to create.

The same service code works under PHP-FPM, in a sequential worker and in Swoole
request coroutines. [See where the list lives and when it clears](docs/README.md#keep-in-mind).

## Installation

```bash
composer require switon/context
```

## Quick Start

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

Have both widgets and the layout use the same DI-managed `AssetList`. The first call
creates the list. Later calls in that scope see the same entries. The runtime must
provide a fresh scope for the next page.

[Run the two-page example](docs/README.md#quick-start) · [Decide where state belongs](docs/design.md#core-problem) · [Troubleshoot stale data](docs/faq.md#reset-contexts)

## License

MIT.
