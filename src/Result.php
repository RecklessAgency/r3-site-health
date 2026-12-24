<?php

namespace Reckless\SiteHealth;

final class Result
{
    /**
     * Most entries kept in meta or in any array inside it.
     */
    public const MAX_META_ITEMS = 500;

    /**
     * How deep arrays may nest inside meta.
     */
    public const MAX_META_DEPTH = 2;

    private const INTEGER_ID = '/\A[0-9]{1,20}\z/';

    private const UUID = '/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/';

    private const ULID = '/\A[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}\z/';

    private const META_KEY = '/\A[A-Za-z0-9_.:+-]{1,64}\z/';

    private const META_STRING = '/\A[A-Za-z0-9_.:+-]{0,64}\z/';

    /**
     * @param  int  $count  Exact number of matching records.
     * @param  array<int, int|string>  $ids  Matching record IDs (capped on output). Integers, UUIDs and ULIDs
     *                                       are printed; anything else is dropped and counted.
     * @param  array<string, int|float|bool|string|array|null>  $meta  Small facts: totals, per-hour peaks, statuses.
     *                                                                 Numbers, booleans, null and short slug-like
     *                                                                 strings are printed; anything else is dropped
     *                                                                 and counted.
     * @param  bool  $snapshot  True when the check reports the current state rather than changes in the window
     *                          (for example who holds a privileged role). The agent compares snapshots day to day.
     */
    public function __construct(
        public readonly int $count,
        public readonly array $ids = [],
        public readonly array $meta = [],
        public readonly bool $snapshot = false,
    ) {}

    /**
     * What the command prints for this result. This is the filter that keeps
     * the output to counts, IDs and small facts, whatever a check returned.
     */
    public function toArray(int $maxIds): array
    {
        $ids = [];
        $idsDropped = 0;
        foreach ($this->ids as $id) {
            if (self::isId($id)) {
                $ids[] = $id;
            } else {
                $idsDropped++;
            }
        }

        $metaDropped = 0;
        $meta = self::filterMeta($this->meta, 0, $metaDropped);

        return [
            'count' => $this->count,
            'snapshot' => $this->snapshot,
            'ids' => array_slice($ids, 0, max(0, $maxIds)),
            'ids_truncated' => count($ids) > $maxIds,
            'ids_dropped' => $idsDropped,
            'meta' => $meta,
            'meta_dropped' => $metaDropped,
        ];
    }

    private static function isId(mixed $id): bool
    {
        if (is_int($id)) {
            return true;
        }

        return is_string($id) && (
            preg_match(self::INTEGER_ID, $id) === 1
            || preg_match(self::UUID, $id) === 1
            || preg_match(self::ULID, $id) === 1
        );
    }

    private static function filterMeta(array $values, int $depth, int &$dropped): array
    {
        $kept = [];
        $seen = 0;

        foreach ($values as $key => $value) {
            if (count($kept) >= self::MAX_META_ITEMS) {
                $dropped += count($values) - $seen;
                break;
            }

            $seen++;

            if (! is_int($key) && preg_match(self::META_KEY, $key) !== 1) {
                $dropped++;

                continue;
            }

            if (is_array($value)) {
                if ($depth >= self::MAX_META_DEPTH) {
                    $dropped++;

                    continue;
                }

                $kept[$key] = self::filterMeta($value, $depth + 1, $dropped);

                continue;
            }

            if (self::isFact($value)) {
                $kept[$key] = $value;
            } else {
                $dropped++;
            }
        }

        return $kept;
    }

    private static function isFact(mixed $value): bool
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return true;
        }

        if (is_float($value)) {
            return is_finite($value);
        }

        return is_string($value) && preg_match(self::META_STRING, $value) === 1;
    }
}
