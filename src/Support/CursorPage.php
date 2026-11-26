<?php

namespace EzHr\Laravel\Support;

use ArrayIterator;
use Closure;
use Countable;
use Generator;
use IteratorAggregate;
use Traversable;

/**
 * One page of a list, with the cursor for the next one.
 *
 *   foreach ($ezhr->employees()->list($cid) as $employee) {}   // this page
 *   foreach ($page->all() as $employee) {}                      // every page, fetched lazily
 *
 * @implements IteratorAggregate<int, mixed>
 */
final class CursorPage implements Countable, IteratorAggregate
{
    /**
     * @param  array<int, mixed>  $items
     * @param  (Closure(string): CursorPage)|null  $fetchNext
     */
    public function __construct(
        private readonly array $items,
        private readonly ?string $nextCursor = null,
        private readonly ?Closure $fetchNext = null,
    ) {}

    /** @return array<int, mixed> */
    public function items(): array
    {
        return $this->items;
    }

    public function nextCursor(): ?string
    {
        return $this->nextCursor;
    }

    public function hasMore(): bool
    {
        return $this->nextCursor !== null && $this->fetchNext !== null;
    }

    public function next(): ?self
    {
        if ($this->nextCursor === null || $this->fetchNext === null) {
            return null;
        }

        return ($this->fetchNext)($this->nextCursor);
    }

    /** Every item of this page and all later pages, one request per page, as you read. */
    public function all(): Generator
    {
        $page = $this;
        while ($page !== null) {
            yield from $page->items;
            $page = $page->next();
        }
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }
}
