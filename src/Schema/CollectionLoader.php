<?php

declare(strict_types=1);

namespace ForkGen\Schema;

/**
 * Validates the "collections" key of routes.yaml and the "collection" key of a route
 * (docs/spec.md, section 26.4): a collection names the directories that hold records, the
 * field with the values and an optional date group, one route turns its values into pages,
 * and two routes may not share one collection.
 *
 * Errors are pushed into the shared list of the SchemaLoader, so the messages keep the
 * report order of the rest of the schema. The set of collections already used by a route
 * lives here, because the "more than one route" check spans the whole schema.
 */
final class CollectionLoader
{
    private const COLLECTION_KEYS = ['source', 'field', 'group', 'values'];

    /** @var array<string, true> collections already used by a route (section 26.4) */
    private array $collectionRoutes = [];

    /**
     * @param list<string> $errors
     *
     * @return array<string, Collection>
     */
    public function collections(mixed $value, string $file, array &$errors): array
    {
        if (!is_array($value) || array_is_list($value)) {
            $errors[] = sprintf('Schema "%s": "collections" must be a map.', $file);

            return [];
        }

        $collections = [];

        foreach ($value as $name => $data) {
            $collection = $this->collection((string) $name, $data, $file, $errors);

            if ($collection !== null) {
                $collections[$collection->name] = $collection;
            }
        }

        return $collections;
    }

    /**
     * @param list<string> $errors
     */
    private function collection(string $name, mixed $data, string $file, array &$errors): ?Collection
    {
        if (!Route::isDirectoryName($name)) {
            $errors[] = sprintf('Invalid collection name "%s" in "%s".', $name, $file);

            return null;
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            $errors[] = sprintf('Collection "%s" in "%s" must be a map.', $name, $file);

            return null;
        }

        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::COLLECTION_KEYS, true)) {
                $errors[] = sprintf('Unknown key "%s" in collection "%s".', (string) $key, $name);
            }
        }

        $source = $this->collectionSource($data['source'] ?? null, $name, $errors);
        $field = $this->collectionField($data['field'] ?? null, $name, $errors);
        $group = $this->collectionGroup($data, $name, $errors);
        $values = $this->collectionValues($data['values'] ?? null, $name, $group, $errors);

        if ($source === null || $field === null) {
            return null;
        }

        return new Collection($name, $source, $field, $group, $values);
    }

    /**
     * "source": the pattern of the record directories, the same patterns as a route path
     * (section 4.3). Returns null when the key is absent or broken.
     *
     * @param list<string> $errors
     */
    private function collectionSource(mixed $value, string $name, array &$errors): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $errors[] = sprintf('Collection "%s" must declare "source".', $name);

            return null;
        }

        $reason = Route::pathError($value);

        if ($reason !== null) {
            $errors[] = sprintf('Invalid "source" "%s" in collection "%s": %s.', $value, $name, $reason);

            return null;
        }

        return Route::normalizePath($value);
    }

    /**
     * "field": the name of the field whose values build the collections of the records.
     * Returns null when the key is absent or broken.
     *
     * @param list<string> $errors
     */
    private function collectionField(mixed $value, string $name, array &$errors): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $errors[] = sprintf('Collection "%s" must declare "field".', $name);

            return null;
        }

        if (!SchemaLoader::isFieldName(trim($value))) {
            $errors[] = sprintf('Invalid field name "%s" in collection "%s".', trim($value), $name);

            return null;
        }

        return trim($value);
    }

    /**
     * "values": values that get empty pages until a record carries them. Only value
     * collections (tags) may declare them: a date group has no value without a record.
     *
     * @param list<string> $errors
     *
     * @return list<string>
     */
    private function collectionValues(mixed $value, string $name, ?string $group, array &$errors): array
    {
        if ($value === null) {
            return [];
        }

        if ($group !== null) {
            $errors[] = sprintf('Collection "%s" with "group" cannot declare "values".', $name);

            return [];
        }

        if (!is_array($value) || !array_is_list($value)) {
            $errors[] = sprintf('Collection "%s": "values" must be a list.', $name);

            return [];
        }

        $values = [];

        foreach ($value as $entry) {
            if (is_int($entry) || is_float($entry)) {
                $entry = (string) $entry;
            }

            if (!is_string($entry) || trim($entry) === '') {
                $errors[] = sprintf('Collection "%s": "values" entries must be non-empty strings.', $name);

                continue;
            }

            $values[] = trim($entry);
        }

        return $values;
    }

    /**
     * "group": "month" or "year" turns the values into date periods; without it a value is
     * a value (tags). Returns null when the key is absent or broken.
     *
     * @param array<mixed> $data
     * @param list<string> $errors
     */
    private function collectionGroup(array $data, string $name, array &$errors): ?string
    {
        if (!array_key_exists('group', $data)) {
            return null;
        }

        $group = $data['group'];

        if ($group === Collection::GROUP_MONTH || $group === Collection::GROUP_YEAR) {
            return $group;
        }

        $errors[] = sprintf(
            'Invalid "group" "%s" in collection "%s": expected "month" or "year".',
            is_scalar($group) ? (string) $group : gettype($group),
            $name,
        );

        return null;
    }

    /**
     * "collection" of a route: the name of a declared collection. The path of the route is
     * the form of a value, so it must repeat the value in wildcard segments, has no "**"
     * and one collection generates the pages of one route (section 26.4). Returns null when
     * the key is broken.
     *
     * @param array<string, Collection> $collections
     * @param list<string>              $errors
     */
    public function routeCollection(mixed $value, string $label, ?string $path, array $collections, array &$errors): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $errors[] = sprintf('Route %s: "collection" must be a non-empty string.', $label);

            return null;
        }

        $name = trim($value);
        $collection = $collections[$name] ?? null;

        if ($collection === null) {
            $errors[] = sprintf('Unknown collection "%s" in route %s.', $name, $label);

            return null;
        }

        if ($path !== null) {
            $this->checkCollectionPath($path, $collection, $errors);
        }

        if (isset($this->collectionRoutes[$name])) {
            $errors[] = sprintf('Collection "%s" is used by more than one route.', $name);
        }

        $this->collectionRoutes[$name] = true;

        return $name;
    }

    /**
     * The path of a collection route is the URL form of a value: one wildcard segment per
     * segment of the value, no "**" (a value is not a tree).
     *
     * @param list<string> $errors
     */
    private function checkCollectionPath(string $path, Collection $collection, array &$errors): void
    {
        $wildcards = 0;

        foreach (Route::segments($path) as $segment) {
            if ($segment === '**') {
                $errors[] = sprintf(
                    'Route "%s" generates collection "%s": "**" is not allowed.',
                    $path,
                    $collection->name,
                );

                return;
            }

            if ($segment === '*') {
                $wildcards++;
            }
        }

        $expected = $collection->segments();

        if ($wildcards !== $expected) {
            $errors[] = sprintf(
                'Route "%s" generates collection "%s"%s and must have %d wildcard segment%s.',
                $path,
                $collection->name,
                $collection->group === null ? '' : sprintf(' with "group: %s"', $collection->group),
                $expected,
                $expected === 1 ? '' : 's',
            );
        }
    }
}
