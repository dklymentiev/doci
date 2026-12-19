<?php
/**
 * Documents list API
 *
 * GET /api/list.php              - every live document, for building a tree
 * GET /api/list.php?q=text       - filter by path or title, case-insensitive
 * GET /api/list.php?recent=20    - the N most recently updated, newest first
 *
 * Every row carries at least `guid` and `path`. The other columns are what a
 * tree view needs in order to render without a second call per row.
 *
 * Authentication: reverse proxy (Remote-User header) OR API key (X-API-Key).
 */

require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../lib/response.php';

header('Content-Type: application/json');

$auth = require_api_auth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error_exit('Only GET is supported', 405);
}

// `recent` is a count, not a flag: the client sends the number of rows it wants to
// show. Clamped because the value arrives from the query string, and an
// unbounded LIMIT here turns any stray request into a full-store read.
$recent = isset($_GET['recent']) ? (int) $_GET['recent'] : 0;
if ($recent < 0)   { $recent = 0; }
if ($recent > 500) { $recent = 500; }

$q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
if (strlen($q) > 200) { $q = substr($q, 0, 200); }

doci_log('list.api.request', ['user' => $auth['user'], 'q' => $q, 'recent' => $recent]);

try {
    $pdo = get_db();

    $sql = 'SELECT guid, path, title, doc_type, summary, created_by, created_at, updated_at
              FROM documents
             WHERE deleted_at IS NULL';
    $params = [];

    if ($q !== '') {
        // ILIKE keeps the match case-insensitive on Postgres without lowering an
        // indexed column for every row in the store.
        $sql .= ' AND (path ILIKE :q OR title ILIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }

    // Recency order only when a count was asked for. Without one the caller is
    // building a tree, and a tree wants a stable alphabetical order.
    $sql .= $recent > 0
        ? ' ORDER BY updated_at DESC NULLS LAST LIMIT ' . $recent
        : ' ORDER BY path ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $documents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    json_success(['documents' => $documents, 'count' => count($documents)]);
} catch (Throwable $e) {
    // The detail goes to the log and never to the caller: a PDO message names
    // the schema, and this endpoint answers a browser.
    doci_log('list.api.error', ['class' => get_class($e), 'message' => $e->getMessage()], 'ERROR');
    json_error('Internal error', 500);
}
