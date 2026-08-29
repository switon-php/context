# Design Rationale {#design-rationale}

## Which fields belong on the service? {#core-problem}

Imagine reviewing a page renderer. A base URL, a URL generator and a list of scripts
all look reasonable as properties. Only the list must start empty on every page.

| Ask this during review | Where the value belongs |
| --- | --- |
| Does every page use the same configured base URL or collaborator? | A property on the shared service. |
| Does a value exist only while one method runs? | A local variable or argument. |
| Does one middleware pass a value to a handler? | A [request attribute](https://github.com/switon-php/http/blob/main/docs/request.md#request). |
| Do several methods accumulate data for this page? | A typed property on the owner's context. |

Moving the list makes the review question concrete. If a new field appears on the
shared service, can the next page safely see the previous page's value?

## Why pass the owner to the manager? {#core-choice}

A layout and an embedded preview can each have a live `AssetList`. Both use the
same state class. Keying state by class would mix their scripts. Passing `$this`
lets the manager distinguish the two lists without a string key.

The default manager caches the declared state type by owner class and looks up
state by object ID within the current scope. Keep the owner alive for that scope.
A shared service held by the container already has that lifetime.

## What if two pages overlap? {#overlapping-requests}

Suppose two Swoole requests use the same `AssetList` service in separate request coroutines.

1. Page A adds `/charts.js` and waits for a database result.
2. Page B adds `/map.js` and renders. Its list contains only `/map.js`.
3. Page A resumes and reads its list. It still contains only `/charts.js`.

The service has the same object ID throughout. Each lookup starts in the current
request’s storage, so the same ID leads to a different list on each page.
Clearing a single shared list when page B finishes would erase page A’s work.
That is why a reset between jobs works only when those jobs run sequentially.

## What happens on a child's first lookup? {#child-lookup}

The default manager checks the selected coroutine's storage first. A hit returns immediately.
For a child with no entry, the following rules apply in order.

| Condition | Result | Event |
| --- | --- | --- |
| State class implements `ContextIsolated` | Create a child-local instance | `ChildContextCreated` |
| Direct parent has exited | Create a local instance | None |
| Direct parent has an entry | Reuse that same object | `ChildContextInherited` |
| Direct parent is live but has no entry | Create an object and fill empty ancestor slots up to the first existing entry | `ChildContextPropagated` |

For example, a grandparent has a list but the parent has never accessed it. A grandchild's
first lookup creates a list shared with the parent. The grandparent keeps its original list.
Only the direct parent supplies inherited state.

When a runtime adapter passes a live coroutine ID to `getContext()`, that coroutine determines
the parent and both event IDs. Application services can leave the ID at zero.

## Why look up the context on every call? {#trade-off}

A shared service can outlive many pages. Saving the first context in a service
property would keep writing to the first page's list after the host starts another
page. A local `$context = $this->getContext()` is fine for several operations within
one call. Resolve it again when the next operation starts.

## See also {#see-also}

- [Run the same service across two pages](README.md#scope-resolution)
- [Diagnose stale state](faq.md#reset-contexts)
