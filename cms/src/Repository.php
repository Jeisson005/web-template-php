<?php

declare(strict_types=1);

namespace MicroCms;

use InvalidArgumentException;

/**
 * Schema-driven generic repository exposing a Payload-compatible REST envelope:
 * { docs, totalDocs, limit, totalPages, page, pagingCounter, hasPrevPage, hasNextPage, prevPage, nextPage }
 */
final class Repository
{
    public function __construct(
        private readonly Database $db,
        private readonly SitePublisher $publisher,
    ) {
    }

    public function getCollectionConfig(string $slug): ?array
    {
        $collections = Bootstrap::schema()['collections'] ?? [];
        return $collections[$slug] ?? null;
    }

    public function allCollections(): array
    {
        return Bootstrap::schema()['collections'] ?? [];
    }

    public function countCollection(string $collection): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM entries WHERE collection = :col');
        $stmt->execute([':col' => $collection]);
        return (int) $stmt->fetchColumn();
    }

    public function find(string $collection, array $query, bool $isAuthenticated): array
    {
        $config = $this->requireCollection($collection);
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = max(1, min(100, (int) ($query['limit'] ?? 10)));
        $sort = (string) ($query['sort'] ?? '-createdAt');

        $sql = 'SELECT * FROM entries WHERE collection = :collection';
        $params = [':collection' => $collection];

        // Draft resiliency: unauthenticated requests NEVER see drafts
        if (!empty($config['drafts']) && !$isAuthenticated) {
            $sql .= ' AND status = :pub_status';
            $params[':pub_status'] = 'published';
        }

        // Fast indexed SQL filters for slug and _status
        $where = isset($query['where']) && is_array($query['where']) ? $query['where'] : [];
        if (isset($where['slug']['equals'])) {
            $sql .= ' AND slug = :slug_eq';
            $params[':slug_eq'] = (string) $where['slug']['equals'];
        }
        if (isset($where['_status']['equals']) && ($isAuthenticated || $where['_status']['equals'] === 'published')) {
            $sql .= ' AND status = :status_eq';
            $params[':status_eq'] = (string) $where['_status']['equals'];
        }

        $direction = str_starts_with($sort, '-') ? 'DESC' : 'ASC';
        $sortField = ltrim($sort, '-');
        $orderColumn = match ($sortField) {
            'updatedAt' => 'updated_at',
            'slug' => 'slug',
            'id' => 'id',
            default => 'created_at',
        };
        $sql .= " ORDER BY {$orderColumn} {$direction}, id {$direction}";

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $docs = array_map(fn (array $row): array => $this->hydrateRow($row, $config), $rows);

        // Apply any additional where[field][op]=val filters and optional ?search= query
        $search = trim((string) ($query['search'] ?? ''));
        if (!empty($where) || $search !== '') {
            $docs = array_values(array_filter($docs, static function (array $doc) use ($where, $search): bool {
                foreach ($where as $field => $ops) {
                    if (!is_array($ops)) {
                        continue;
                    }
                    $actual = self::extractDotValue($doc, (string) $field);
                    foreach ($ops as $op => $expected) {
                        $actualStr = is_scalar($actual) ? (string) $actual : '';
                        $expectedStr = (string) $expected;
                        $match = match ($op) {
                            'equals' => $actualStr === $expectedStr,
                            'not_equals' => $actualStr !== $expectedStr,
                            'contains', 'like' => str_contains(strtolower($actualStr), strtolower($expectedStr)),
                            default => true,
                        };
                        if (!$match) {
                            return false;
                        }
                    }
                }

                if ($search !== '') {
                    $haystack = strtolower(json_encode($doc, JSON_UNESCAPED_UNICODE) ?: '');
                    if (!str_contains($haystack, strtolower($search))) {
                        return false;
                    }
                }

                return true;
            }));
        }

        $totalDocs = count($docs);
        $totalPages = max(1, (int) ceil($totalDocs / $limit));
        $offset = ($page - 1) * $limit;
        $sliced = array_slice($docs, $offset, $limit);

        return [
            'docs' => $sliced,
            'totalDocs' => $totalDocs,
            'limit' => $limit,
            'totalPages' => $totalPages,
            'page' => $page,
            'pagingCounter' => $offset + 1,
            'hasPrevPage' => $page > 1,
            'hasNextPage' => $page < $totalPages,
            'prevPage' => $page > 1 ? $page - 1 : null,
            'nextPage' => $page < $totalPages ? $page + 1 : null,
        ];
    }

    public function findById(string $collection, int $id, bool $isAuthenticated): ?array
    {
        $config = $this->requireCollection($collection);
        $stmt = $this->db->pdo()->prepare('SELECT * FROM entries WHERE collection = :col AND id = :id LIMIT 1');
        $stmt->execute([':col' => $collection, ':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        if (!empty($config['drafts']) && !$isAuthenticated && ($row['status'] ?? 'published') !== 'published') {
            return null;
        }
        return $this->hydrateRow($row, $config);
    }

    public function create(string $collection, array $input): array
    {
        $config = $this->requireCollection($collection);
        $clean = $this->validateAndNormalize($config, $input, null);
        $slug = isset($clean['slug']) ? (string) $clean['slug'] : null;

        if ($slug !== null && $slug !== '') {
            $this->assertUniqueSlug($collection, $slug, null);
        }

        $status = !empty($config['drafts'])
            ? (in_array(($input['_status'] ?? 'published'), ['draft', 'published'], true) ? (string) ($input['_status'] ?? 'published') : 'draft')
            : 'published';

        $now = Bootstrap::nowIso();
        $stmt = $this->db->pdo()->prepare('
            INSERT INTO entries (collection, slug, status, data_json, created_at, updated_at)
            VALUES (:collection, :slug, :status, :data, :created, :updated)
        ');
        $stmt->execute([
            ':collection' => $collection,
            ':slug' => $slug,
            ':status' => $status,
            ':data' => json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':created' => $now,
            ':updated' => $now,
        ]);

        if (!empty($config['marksDirty'])) {
            $this->publisher->markDirty();
        }

        $id = (int) $this->db->pdo()->lastInsertId();
        return $this->findById($collection, $id, true) ?? array_merge(['id' => $id], $clean);
    }

    public function update(string $collection, int $id, array $input): array
    {
        $config = $this->requireCollection($collection);
        $stmt = $this->db->pdo()->prepare('SELECT * FROM entries WHERE collection = :col AND id = :id LIMIT 1');
        $stmt->execute([':col' => $collection, ':id' => $id]);
        $existingRow = $stmt->fetch();
        if (!$existingRow) {
            throw new InvalidArgumentException('Document not found.');
        }

        $existingData = json_decode((string) $existingRow['data_json'], true) ?: [];
        $mergedInput = array_merge($existingData, $input);
        foreach ($config['fields'] as $field) {
            if (($field['type'] ?? '') === 'group' && isset($existingData[$field['name']]) && isset($input[$field['name']]) && is_array($input[$field['name']])) {
                $mergedInput[$field['name']] = array_merge((array) $existingData[$field['name']], $input[$field['name']]);
            }
        }

        $clean = $this->validateAndNormalize($config, $mergedInput, $id);
        $slug = isset($clean['slug']) ? (string) $clean['slug'] : null;

        if ($slug !== null && $slug !== '') {
            $this->assertUniqueSlug($collection, $slug, $id);
        }

        $status = !empty($config['drafts'])
            ? (in_array(($input['_status'] ?? $existingRow['status']), ['draft', 'published'], true) ? (string) ($input['_status'] ?? $existingRow['status']) : (string) $existingRow['status'])
            : 'published';

        $now = Bootstrap::nowIso();
        $upd = $this->db->pdo()->prepare('
            UPDATE entries SET slug = :slug, status = :status, data_json = :data, updated_at = :updated
            WHERE collection = :col AND id = :id
        ');
        $upd->execute([
            ':slug' => $slug,
            ':status' => $status,
            ':data' => json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':updated' => $now,
            ':col' => $collection,
            ':id' => $id,
        ]);

        if (!empty($config['marksDirty'])) {
            $this->publisher->markDirty();
        }

        return $this->findById($collection, $id, true) ?? array_merge(['id' => $id], $clean);
    }

    public function delete(string $collection, int $id): bool
    {
        $config = $this->requireCollection($collection);
        $stmt = $this->db->pdo()->prepare('DELETE FROM entries WHERE collection = :col AND id = :id');
        $stmt->execute([':col' => $collection, ':id' => $id]);
        $deleted = $stmt->rowCount() > 0;
        if ($deleted && !empty($config['marksDirty'])) {
            $this->publisher->markDirty();
        }
        return $deleted;
    }

    private function requireCollection(string $slug): array
    {
        $config = $this->getCollectionConfig($slug);
        if ($config === null) {
            throw new InvalidArgumentException("Unknown collection: {$slug}");
        }
        return $config;
    }

    private function assertUniqueSlug(string $collection, string $slug, ?int $ignoreId): void
    {
        $sql = 'SELECT id FROM entries WHERE collection = :col AND slug = :slug';
        $params = [':col' => $collection, ':slug' => $slug];
        if ($ignoreId !== null) {
            $sql .= ' AND id != :ignore_id';
            $params[':ignore_id'] = $ignoreId;
        }
        $stmt = $this->db->pdo()->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        if ($stmt->fetch()) {
            throw new InvalidArgumentException("Slug '{$slug}' is already in use.");
        }
    }

    private function validateAndNormalize(array $config, array $input, ?int $existingId): array
    {
        $result = [];
        $errors = [];

        foreach ($config['fields'] as $field) {
            $name = (string) $field['name'];
            $type = (string) ($field['type'] ?? 'text');
            $required = !empty($field['required']);

            if ($type === 'group') {
                $groupInput = isset($input[$name]) && is_array($input[$name]) ? $input[$name] : [];
                $groupResult = [];
                foreach (($field['fields'] ?? []) as $sub) {
                    $subName = (string) $sub['name'];
                    $val = isset($groupInput[$subName]) ? trim((string) $groupInput[$subName]) : '';
                    if (!empty($sub['required']) && $val === '') {
                        $errors[] = ($sub['label'] ?? $subName) . ' is required.';
                    }
                    $groupResult[$subName] = $val;
                }
                $result[$name] = $groupResult;
                continue;
            }

            if ($type === 'slug') {
                $raw = isset($input[$name]) ? trim((string) $input[$name]) : '';
                if ($raw === '' && !empty($field['from']) && !empty($input[$field['from']])) {
                    $raw = (string) $input[$field['from']];
                }
                $slug = self::slugify($raw);
                if ($required && $slug === '') {
                    $errors[] = ($field['label'] ?? $name) . ' is required.';
                }
                $result[$name] = $slug;
                continue;
            }

            if ($type === 'richtext') {
                $raw = $input[$name] ?? ($input[$name . 'Markdown'] ?? '');
                if (is_array($raw) && isset($raw['root']['children'])) {
                    // Caller passed a Lexical AST directly via API
                    $result[$name] = $raw;
                } else {
                    $markdown = is_string($raw) ? trim($raw) : '';
                    if ($required && $markdown === '') {
                        $errors[] = ($field['label'] ?? $name) . ' is required.';
                    }
                    $result[$name . 'Markdown'] = $markdown;
                    $result[$name] = MarkdownToLexical::convert($markdown);
                }
                continue;
            }

            if ($type === 'email') {
                $val = isset($input[$name]) ? trim((string) $input[$name]) : '';
                if ($required && $val === '') {
                    $errors[] = ($field['label'] ?? $name) . ' is required.';
                } elseif ($val !== '' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = ($field['label'] ?? $name) . ' must be a valid email address.';
                }
                $result[$name] = $val;
                continue;
            }

            if ($type === 'checkbox') {
                $result[$name] = !empty($input[$name]);
                continue;
            }

            $val = isset($input[$name]) ? trim((string) $input[$name]) : '';
            if ($required && $val === '') {
                $errors[] = ($field['label'] ?? $name) . ' is required.';
            }
            $result[$name] = $val;
        }

        if (!empty($errors)) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }

        return $result;
    }

    private function hydrateRow(array $row, array $config): array
    {
        $data = json_decode((string) $row['data_json'], true) ?: [];

        // Ensure richtext fields always serialize as Lexical AST for Astro RichText.astro
        foreach ($config['fields'] as $field) {
            if (($field['type'] ?? '') === 'richtext') {
                $name = (string) $field['name'];
                if (isset($data[$name]) && is_string($data[$name])) {
                    $data[$name . 'Markdown'] = $data[$name];
                    $data[$name] = MarkdownToLexical::convert($data[$name]);
                } elseif (!isset($data[$name]) && isset($data[$name . 'Markdown'])) {
                    $data[$name] = MarkdownToLexical::convert((string) $data[$name . 'Markdown']);
                }
            }
        }

        $doc = array_merge(['id' => (int) $row['id']], $data);
        if (!empty($config['drafts'])) {
            $doc['_status'] = (string) ($row['status'] ?? 'published');
        }
        $doc['createdAt'] = (string) $row['created_at'];
        $doc['updatedAt'] = (string) $row['updated_at'];

        return $doc;
    }

    public static function slugify(string $value): string
    {
        $value = strtolower(trim($value));
        $trans = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if (is_string($trans) && $trans !== '') {
            $value = $trans;
        }
        $value = (string) preg_replace('/[^a-z0-9]+/', '-', $value);
        return trim($value, '-');
    }

    private static function extractDotValue(array $doc, string $path): mixed
    {
        $current = $doc;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }
        return $current;
    }
}
