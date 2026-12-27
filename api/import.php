<?php
/**
 * PRISMA-SLR - API: .bib file import
 * POST /api/import.php
 *   - Multipart/form-data: file (.bib file), project_id, source_name, source_type, search_string, search_date
 *
 * GET /api/import.php?project_id=N  → list the project's sources
 * DELETE /api/import.php?source_id=N → delete a source and its articles
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/api_guard.php';
require_once __DIR__ . '/../lib/BibTexParser.php';
require_once __DIR__ . '/../lib/RisParser.php';
require_once __DIR__ . '/../lib/PubMedXmlParser.php';
require_once __DIR__ . '/../lib/CsvParser.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

requireApiAuth();

$pdo    = getDB();
$method = $_SERVER['REQUEST_METHOD'];

// -----------------------------------------------------------------
switch ($method) {
// -----------------------------------------------------------------

case 'GET':
    $projectId = isset($_GET['project_id']) ? (int) $_GET['project_id'] : null;
    if ($projectId) requireProjectAccess(getDB(), (int) $projectId);
    if (!$projectId) jsonResponse(['error' => true, 'message' => 'project_id obrigatório'], 422);

    $stmt = $pdo->prepare("
        SELECT ss.*,
               COUNT(a.id) AS article_count
        FROM search_sources ss
        LEFT JOIN articles a ON a.source_id = ss.id
        WHERE ss.project_id = ?
        GROUP BY ss.id
        ORDER BY ss.imported_at DESC
    ");
    $stmt->execute([$projectId]);
    jsonResponse($stmt->fetchAll());
    break;

// -----------------------------------------------------------------
case 'DELETE':
    $sourceId = isset($_GET['source_id']) ? (int) $_GET['source_id'] : null;
    if (!$sourceId) jsonResponse(['error' => true, 'message' => 'source_id obrigatório'], 422);

    // Only users with access to the source's project
    $stmt = $pdo->prepare("SELECT project_id FROM search_sources WHERE id = ?");
    $stmt->execute([$sourceId]);
    $projectId = (int) $stmt->fetchColumn();
    if (!$projectId) jsonResponse(['error' => true, 'message' => 'Fonte não encontrada'], 404);
    requireProjectAccess($pdo, $projectId);

    // Delete linked articles first, then the source
    $pdo->prepare("DELETE FROM articles WHERE source_id = ?")->execute([$sourceId]);
    $pdo->prepare("DELETE FROM search_sources WHERE id = ?")->execute([$sourceId]);

    jsonResponse(['success' => true, 'message' => 'Fonte e artigos excluídos']);
    break;

// -----------------------------------------------------------------
case 'POST':
    // Basic validation
    $projectId  = isset($_POST['project_id'])  ? (int) $_POST['project_id']  : 0;
    if ($projectId) requireProjectAccess(getDB(), (int) $projectId);
    $sourceName = trim($_POST['source_name']   ?? 'Desconhecida');
    $sourceType = trim($_POST['source_type']   ?? 'other');
    $searchStr  = trim($_POST['search_string'] ?? '');
    $searchDate = trim($_POST['search_date']   ?? '') ?: null;
    $searchFilt = trim($_POST['search_filters'] ?? '');

    if (!$projectId) jsonResponse(['error' => true, 'message' => 'project_id obrigatório'], 422);

    // Verify project
    $stmt = $pdo->prepare("SELECT id FROM projects WHERE id = ?");
    $stmt->execute([$projectId]);
    if (!$stmt->fetch()) {
        jsonResponse(['error' => true, 'message' => 'Projeto não encontrado'], 404);
    }

    // Verify upload
    if (empty($_FILES['file'])) {
        jsonResponse(['error' => true, 'message' => 'Arquivo .bib não enviado'], 422);
    }

    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        jsonResponse(['error' => true, 'message' => 'Erro no upload: código ' . $file['error']], 422);
    }

    // Validate extension
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowedExts = ['bib', 'txt', 'ris', 'xml', 'csv'];
    if (!in_array($ext, $allowedExts)) {
        jsonResponse(['error' => true, 'message' => 'Extensão não suportada. Use .bib, .ris, .xml, .csv ou .txt'], 422);
    }

    // Limit size: 50 MB
    if ($file['size'] > 50 * 1024 * 1024) {
        jsonResponse(['error' => true, 'message' => 'Arquivo muito grande (máx. 50 MB)'], 422);
    }

    $content = file_get_contents($file['tmp_name']);
    if ($content === false) {
        jsonResponse(['error' => true, 'message' => 'Não foi possível ler o arquivo'], 500);
    }

    // Select parser based on extension (auto-detect for .txt)
    if ($ext === 'csv') {
        $parser = new CsvParser();
        $sourceType = 'scopus'; // CSV is the Scopus export format
    } elseif ($ext === 'ris') {
        $parser = new RisParser();
    } elseif ($ext === 'xml') {
        $parser = new PubMedXmlParser();
        $sourceType = 'pubmed'; // XML is always PubMed
    } elseif ($ext === 'txt') {
        // Auto-detect: RIS starts with "TY  -", BibTeX starts with "@"
        $preview = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $content));
        if (preg_match('/^TY\s*[-–]/m', $preview)) {
            $parser = new RisParser();
        } else {
            $parser = new BibTexParser();
        }
    } else {
        $parser = new BibTexParser();
    }

    $result   = $parser->parse($content, $sourceType);
    $entries  = $result['entries'];
    $parseLog = $result['log'];

    if (empty($entries)) {
        jsonResponse([
            'error'   => true,
            'message' => 'Nenhuma entrada válida encontrada no arquivo',
            'log'     => $parseLog,
        ], 422);
    }

    // A single value longer than its column made the database refuse the whole file. Text is cut at the limit;
    // identifiers are dropped instead, because a shortened DOI would point somewhere else.
    $adjusted = 0;
    $cut = function ($v, int $max, bool $isId = false) use (&$adjusted) {
        if ($v === null || mb_strlen((string) $v) <= $max) return $v;
        $adjusted++;
        return $isId ? null : mb_substr((string) $v, 0, $max);
    };

    // Create the source record
    $pdo->beginTransaction();
    try {
        $stmtSrc = $pdo->prepare("
            INSERT INTO search_sources
                (project_id, name, source_type, search_string, search_filters, search_date, file_name, total_imported)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtSrc->execute([
            $projectId, $cut($sourceName, 100), $sourceType,
            $searchStr ?: null, $searchFilt ?: null, $searchDate,
            $cut($file['name'], 255), 0
        ]);
        $sourceId = (int) $pdo->lastInsertId();

        // ----- Insert each article -----
        $stmtArt = $pdo->prepare("
            INSERT INTO articles
                (project_id, source_id, source_type, source_key,
                 title, abstract, year, document_type, language,
                 journal, volume, issue, pages, article_number,
                 issn, eissn, isbn, doi, url, eid, wos_id, pubmed_id,
                 publisher, cited_by, open_access, raw_bibtex)
            VALUES
                (?, ?, ?, ?,
                 ?, ?, ?, ?, ?,
                 ?, ?, ?, ?, ?,
                 ?, ?, ?, ?, ?, ?, ?, ?,
                 ?, ?, ?, ?)
        ");

        $stmtAuthor    = $pdo->prepare("INSERT IGNORE INTO authors (full_name, normalized_name) VALUES (?, ?)");
        $stmtGetAuthor = $pdo->prepare("SELECT id FROM authors WHERE normalized_name = ?");
        $stmtArtAut    = $pdo->prepare("INSERT IGNORE INTO article_authors (article_id, author_id, position) VALUES (?, ?, ?)");
        $stmtKw        = $pdo->prepare("INSERT INTO article_keywords (article_id, keyword, keyword_type) VALUES (?, ?, ?)");
        $stmtAff       = $pdo->prepare("INSERT INTO article_affiliations (article_id, institution, country) VALUES (?, ?, ?)");

        $importedCount = 0;
        $errors        = [];

        // In-memory cache of authors already resolved in this import (normalized_name => id).
        // In academic databases the same author appears in many articles; without this, each
        // occurrence would cost 1 INSERT IGNORE + 1 SELECT on the database — the main bottleneck
        // for large files (Cloudflare drops the connection after ~100s of origin being stalled).
        $authorIdCache = [];

        foreach ($entries as $entry) {
            if (empty($entry['title'])) {
                $errors[] = ['key' => $entry['source_key'] ?? 'desconhecido', 'reason' => 'Título ausente'];
                continue;
            }

            $stmtArt->execute([
                $projectId, $sourceId,
                $entry['source_type'] ?? $sourceType,
                $cut($entry['source_key']  ?? null, 255),
                $entry['title'],
                $entry['abstract']       ?? null,
                intOrNull($entry['year'] ?? null),
                $cut($entry['document_type']  ?? null, 100),
                $cut($entry['language']       ?? 'English', 20),
                $cut($entry['journal']        ?? null, 500),
                $cut($entry['volume']         ?? null, 50),
                $cut($entry['issue']          ?? null, 50),
                $cut($entry['pages']          ?? null, 100),
                $cut($entry['article_number'] ?? null, 100),
                $cut($entry['issn']           ?? null, 30, true),
                $cut($entry['eissn']          ?? null, 30, true),
                $cut($entry['isbn']           ?? null, 200, true),
                $cut($entry['doi']            ?? null, 255, true),
                $entry['url']            ?? null,
                $cut($entry['eid']            ?? null, 150, true),
                $cut($entry['wos_id']         ?? null, 150, true),
                $cut($entry['pubmed_id']      ?? null, 50, true),
                $cut($entry['publisher']      ?? null, 500),
                intOrNull($entry['cited_by']  ?? null) ?? 0,
                intOrNull($entry['open_access'] ?? null) ?? 0,
                $entry['raw_bibtex']     ?? null,
            ]);
            $articleId = (int) $pdo->lastInsertId();
            $importedCount++;

            // Authors
            foreach (($entry['authors'] ?? []) as $pos => $authorName) {
                $normalized = normalizeAuthorName($authorName);

                if (isset($authorIdCache[$normalized])) {
                    $authorId = $authorIdCache[$normalized];
                } else {
                    $stmtAuthor->execute([$authorName, $normalized]);
                    $stmtGetAuthor->execute([$normalized]);
                    $authorRow = $stmtGetAuthor->fetch();
                    $authorId  = $authorRow['id'] ?? null;
                    $authorIdCache[$normalized] = $authorId;
                }

                if ($authorId) {
                    $stmtArtAut->execute([$articleId, $authorId, $pos + 1]);
                }
            }

            // Author keywords
            foreach (($entry['keywords_author'] ?? []) as $kw) {
                if (!empty($kw)) $stmtKw->execute([$articleId, $cut($kw, 500), 'author']);
            }
            // Keywords-Plus (WoS)
            foreach (($entry['keywords_plus'] ?? []) as $kw) {
                if (!empty($kw)) $stmtKw->execute([$articleId, $cut($kw, 500), 'plus']);
            }
            // Indexed keywords (Scopus Index Keywords / MeSH)
            foreach (($entry['keywords_indexed'] ?? []) as $kw) {
                if (!empty($kw)) $stmtKw->execute([$articleId, $cut($kw, 500), 'indexed']);
            }

            // Affiliations
            foreach (($entry['affiliations'] ?? []) as $aff) {
                $stmtAff->execute([$articleId, $aff['institution'] ?? '', $cut($aff['country'] ?? '', 150)]);
            }
        }

        // Update the total imported count on the source
        $pdo->prepare("UPDATE search_sources SET total_imported = ? WHERE id = ?")->execute([$importedCount, $sourceId]);

        $pdo->commit();

        jsonResponse([
            'success'         => true,
            'message'         => "Importação concluída",
            'source_id'       => $sourceId,
            'total_parsed'    => count($entries),
            'total_adjusted'  => $adjusted,
            'total_imported'  => $importedCount,
            'total_errors'    => count($errors),
            'errors'          => $errors,
            'parse_log'       => $parseLog,
        ], 201);

    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonResponse(['error' => true, 'message' => 'Erro durante importação: ' . $e->getMessage()], 500);
    }
    break;

// -----------------------------------------------------------------
default:
    jsonResponse(['error' => true, 'message' => 'Método não suportado'], 405);
}

// -----------------------------------------------------------------
// Converts to integer or returns null (avoids an empty string in MySQL INT fields)
// -----------------------------------------------------------------
function intOrNull(mixed $val): ?int
{
    if ($val === null || $val === '' || $val === false) return null;
    return (int) $val;
}

// Normalizes the author name for deduplication
// -----------------------------------------------------------------
function normalizeAuthorName(string $name): string
{
    $name = mb_strtolower(trim($name));
    // Remove diacritical characters
    $name = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
    // Remove punctuation except hyphen
    $name = preg_replace('/[^a-z\s\-]/', '', $name);
    $name = preg_replace('/\s+/', ' ', $name);
    return trim($name);
}
