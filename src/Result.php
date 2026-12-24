<?php

namespace Reckless\SiteHealth;

final class Result
{
    /**
     * @param  int  $count  Exact number of matching records.
     * @param  array<int, int|string>  $ids  Matching record IDs (capped on output).
     * @param  array<string, int|float|bool|string|array|null>  $meta  Small facts: totals, per-hour peaks, statuses.
     * @param  bool  $snapshot  True when the check reports the current state rather than changes in the window
     *                          (for example who holds a privileged role). The agent compares snapshots day to day.
     */
    public function __construct(
        public readonly int $count,
        public readonly array $ids = [],
        public readonly array $meta = [],
        public readonly bool $snapshot = false,
    ) {}

    public function toArray(int $maxIds): array
    {
        $ids = array_values($this->ids);

        return [
            'count' => $this->count,
            'snapshot' => $this->snapshot,
            'ids' => array_slice($ids, 0, $maxIds),
            'ids_truncated' => count($ids) > $maxIds,
            'meta' => $this->meta,
        ];
    }
}
