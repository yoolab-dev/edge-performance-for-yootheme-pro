<?php

declare(strict_types=1);

namespace EdgePerf;

/**
 * Purges the throttle held back, run once when they are due. Items are page paths (WordPress) or
 * full URLs (Joomla). Page items keep the earliest due time, so a steady stream of reports cannot
 * postpone the retry. A queued purge-all keeps the latest one instead: it must not run before its own
 * throttle window ends, and new pages cannot bring it forward. Past MAX_ITEMS the queue turns into
 * one purge-all, so the stored state stays small whatever the reports say.
 */
final class PendingPurges
{
    public const MAX_ITEMS = 200;

    /** @param list<string> $items */
    private function __construct(
        public readonly array $items,
        public readonly bool $all,
        public readonly int $due,
    ) {}

    public static function empty(): self
    {
        return new self([], false, 0);
    }

    public static function fromJson(?string $json): self
    {
        $data = json_decode($json ?? '', true);
        if (!is_array($data) || !is_int($data['due'] ?? null)) {
            return self::empty();
        }
        $items = array_values(array_filter(is_array($data['items'] ?? null) ? $data['items'] : [], 'is_string'));

        return new self(array_slice($items, 0, self::MAX_ITEMS), ($data['all'] ?? false) === true, $data['due']);
    }

    public function toJson(): string
    {
        return (string) json_encode(['items' => $this->items, 'all' => $this->all, 'due' => $this->due], JSON_UNESCAPED_SLASHES);
    }

    public function isEmpty(): bool
    {
        return !$this->all && $this->items === [];
    }

    public function isDue(int $now): bool
    {
        return !$this->isEmpty() && $now >= $this->due;
    }

    public function withItem(string $item, int $due): self
    {
        if ($this->all) {
            return $this; // the queued purge-all covers this page
        }
        $earliest = $this->isEmpty() ? $due : min($this->due, $due);
        if (in_array($item, $this->items, true)) {
            return new self($this->items, false, $earliest);
        }
        if (count($this->items) >= self::MAX_ITEMS) {
            return new self([], true, $earliest);
        }

        return new self([...$this->items, $item], false, $earliest);
    }

    /** A pending purge-all covers every page, so the item list is dropped. */
    public function withAll(int $due): self
    {
        return new self([], true, $this->isEmpty() ? $due : max($this->due, $due));
    }
}
