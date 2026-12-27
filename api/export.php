<?php
/**
 * PRISMA-SLR - API: Export
 * GET /api/export.php?project_id=N&format=FORMAT&scope=SCOPE
 *
 * Formats: csv, bibtex, json, package (ZIP with the full review record)
 * Scope:
 *  - all       every record, except confirmed duplicates
 *  - screened  approved at screening (went to full text), including those excluded later
 *  - included  final corpus
 *  - excluded  excluded at screening or eligibility (without duplicates), with phase,
 *              reason, reviewer and date
 *
 * Blinding: a blind reviewer only gets their own decisions; owner, admin and support get
 * everyone's (the same roles that already see the votes in the conflicts).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/api_guard.php';
require_once __DIR__ . '/../lib/LatexText.php';
require_once __DIR__ . '/screening_status.php';

$apiUser = requireApiAuth();
$userId  = (int) $apiUser['id'];

// Large projects (~20,000 records with abstracts and decisions) need more than 128 MB
@ini_set('memory_limit', '512M');
@set_time_limit(300);

$projectId = isset($_GET['project_id']) ? (int) $_GET['project_id'] : null;
if ($projectId) requireProjectAccess(getDB(), (int) $projectId);
$format    = strtolower($_GET['format'] ?? 'csv');
$scope     = $_GET['scope'] ?? 'included';

if (!$projectId) {
    header('Content-Type: application/json');
    echo json_encode(['error' => true, 'message' => 'project_id obrigatório']);
    exit;
}
if (!in_array($scope, ['all', 'screened', 'included', 'excluded'], true)) $scope = 'included';

$pdo = getDB();

// Project
$stmt = $pdo->prepare("SELECT * FROM projects WHERE id = ?");
$stmt->execute([$projectId]);
$project = $stmt->fetch();
if (!$project) {
    header('Content-Type: application/json');
    echo json_encode(['error' => true, 'message' => 'Projeto não encontrado']);
    exit;
}

$myRole       = projectRole($pdo, $projectId, $userId);
$canSeeOthers = in_array($myRole, ['owner', 'admin', 'support'], true);
$mode         = $project['screening_mode'] ?: 'single';
$ownerId      = (int) ($project['user_id'] ?? 0);

// Scope — export uses the project's official corpus (not personal), so that
// all reviewers export the same set and can work on it together.
$where  = "a.project_id = ?";
$params = [$projectId];
if ($format !== 'package') {
    if ($scope === 'included')     $where .= " AND a.status = 'included' AND a.is_duplicate = 0";
    elseif ($scope === 'screened') $where .= " AND a.is_duplicate = 0 AND " . passedScreeningSql($pdo, (int) $projectId);
    elseif ($scope === 'excluded') $where .= " AND a.status = 'excluded' AND a.is_duplicate = 0";
    else                           $where .= " AND a.is_duplicate = 0";
}

// Filters by a single imported source/database (optional)
$sourceId = isset($_GET['source_id']) ? (int) $_GET['source_id'] : 0;
if ($sourceId) {
    $where   .= " AND a.source_id = ?";
    $params[] = $sourceId;
}

// Fetch articles
$stmt = $pdo->prepare("
    SELECT a.id, a.title, a.abstract, a.year, a.document_type, a.language, a.journal, a.volume, a.issue,
           a.pages, a.article_number, a.issn, a.isbn, a.doi, a.url, a.publisher, a.cited_by, a.open_access,
           a.status, a.is_duplicate, a.duplicate_of,
           ss.name AS source_name
    FROM articles a
    LEFT JOIN search_sources ss ON ss.id = a.source_id
    WHERE $where
    ORDER BY a.year DESC, a.title
");
$stmt->execute($params);
$articles = $stmt->fetchAll();

// For each article, fetch authors and keywords
$ids = array_column($articles, 'id');
$authorMap  = [];
$keywordMap = [];

if (!empty($ids)) {
    $ph = implode(',', array_fill(0, count($ids), '?'));

    $stmtAut = $pdo->prepare("
        SELECT aa.article_id, GROUP_CONCAT(au.full_name ORDER BY aa.position SEPARATOR ' and ') AS authors
        FROM article_authors aa JOIN authors au ON au.id = aa.author_id
        WHERE aa.article_id IN ($ph) GROUP BY aa.article_id
    ");
    $stmtAut->execute($ids);
    foreach ($stmtAut->fetchAll() as $row) {
        $authorMap[$row['article_id']] = $row['authors'];
    }

    $stmtKw = $pdo->prepare("
        SELECT article_id, GROUP_CONCAT(keyword ORDER BY keyword SEPARATOR '; ') AS keywords
        FROM article_keywords WHERE keyword_type = 'author' AND article_id IN ($ph)
        GROUP BY article_id
    ");
    $stmtKw->execute($ids);
    foreach ($stmtKw->fetchAll() as $row) {
        $keywordMap[$row['article_id']] = $row['keywords'];
    }
}

// -----------------------------------------------------------------
// Review record: decisions, reasons, reviewers, dates, AI and quality
// -----------------------------------------------------------------
$supportIds = array_map('intval', $pdo->query(
    "SELECT user_id FROM project_members WHERE project_id = " . (int) $projectId . " AND role = 'support'"
)->fetchAll(PDO::FETCH_COLUMN));

$decisionsByArticle = [];   // [article_id][] = decision row (visible to whoever exports)
$allDecisions       = [];   // used for the official decision (status)
$stmt = $pdo->prepare("
    SELECT sd.id, sd.article_id, sd.reviewer_id, sd.is_consensus, sd.phase, sd.decision, sd.reason_id,
           sd.notes, sd.decided_at, er.reason, u.name AS reviewer_name
    FROM screening_decisions sd
    JOIN articles a ON a.id = sd.article_id
    LEFT JOIN exclusion_reasons er ON er.id = sd.reason_id
    LEFT JOIN users u ON u.id = sd.reviewer_id
    WHERE a.project_id = ?
    ORDER BY sd.decided_at, sd.id
");
$stmt->execute([$projectId]);
foreach ($stmt->fetchAll() as $d) {
    $allDecisions[$d['article_id']][] = $d;
    $own = $d['reviewer_id'] === null || (int) $d['reviewer_id'] === $userId;
    if ($canSeeOthers || $own || (int) $d['is_consensus'] === 1) {
        $decisionsByArticle[$d['article_id']][] = $d;
    }
}

$aiByArticle = [];
$aiRows = [];
// The table only exists in installations that store the AI suggestions
if ($pdo->query("SHOW TABLES LIKE 'ai_suggestions'")->fetchColumn()) {
    $stmt = $pdo->prepare("
        SELECT s.* FROM ai_suggestions s
        JOIN articles a ON a.id = s.article_id
        WHERE a.project_id = ? ORDER BY s.id
    ");
    $stmt->execute([$projectId]);
    $aiRows = $stmt->fetchAll();
}
foreach ($aiRows as $s) $aiByArticle[$s['article_id']] = $s;   // the latest one stays

$qualityByArticle = [];
$stmt = $pdo->prepare("
    SELECT qa.article_id, qi.name AS instrument, qq.question, qq.sort_order, qa.answer, qa.notes, qa.updated_at
    FROM quality_answers qa
    JOIN quality_questions qq ON qq.id = qa.question_id
    JOIN quality_instruments qi ON qi.id = qq.instrument_id
    JOIN articles a ON a.id = qa.article_id
    WHERE a.project_id = ?
    ORDER BY qa.article_id, qq.sort_order, qq.id
");
$stmt->execute([$projectId]);
$qualityRows = $stmt->fetchAll();
foreach ($qualityRows as $q) $qualityByArticle[$q['article_id']][] = $q;

$decLabel = ['include' => 'incluir', 'exclude' => 'excluir', 'uncertain' => 'incerto'];
$phaseLabel = ['screening' => 'triagem', 'eligibility' => 'elegibilidade'];
$aiLabel = ['include' => 'incluir', 'exclude' => 'excluir', 'insufficient_information' => 'informação insuficiente'];
$qLabel = ['yes' => 'sim', 'no' => 'não', 'unclear' => 'incerto', 'na' => 'não se aplica'];

// Add authors/keywords and the review record to each article
foreach ($articles as &$art) {
    foreach (['title', 'journal', 'publisher', 'abstract'] as $f) {
        if (isset($art[$f])) $art[$f] = latexToUtf8($art[$f]);
    }
    $art['authors_str']  = latexToUtf8($authorMap[$art['id']] ?? '');
    $art['keywords_str'] = latexToUtf8($keywordMap[$art['id']] ?? '');

    $rows = $allDecisions[$art['id']] ?? [];
    $off  = ['screening'   => officialDecision($rows, 'screening',   $mode, $ownerId, $supportIds),
             'eligibility' => officialDecision($rows, 'eligibility', $mode, $ownerId, $supportIds)];

    // Phase and reason of the official exclusion
    $excl = null;
    if ($art['status'] === 'excluded') {
        if (($off['screening']['decision'] ?? '') === 'exclude')       $excl = $off['screening'];
        elseif (($off['eligibility']['decision'] ?? '') === 'exclude') $excl = $off['eligibility'];
    }
    $final = $excl ?? ($off['eligibility'] ?: $off['screening']);
    if ($excl && !$canSeeOthers && (int) $excl['is_consensus'] === 0
        && $excl['reviewer_id'] !== null && (int) $excl['reviewer_id'] !== $userId) {
        // blind reviewer: official outcome without revealing who voted
        $excl = $excl + ['_hidden' => true];
    }
    $art['exclusion_phase']  = $excl ? $phaseLabel[$excl['phase']] : '';
    $art['exclusion_reason'] = $excl ? (string) ($excl['reason'] ?? '') : '';
    $art['decision_notes']   = ($excl && empty($excl['_hidden'])) ? (string) ($excl['notes'] ?? '') : '';
    $art['final_decided_at'] = $final['decided_at'] ?? '';

    $art['decisions'] = array_map(fn($d) => [
        'phase'      => $d['phase'],
        'reviewer'   => (int) $d['is_consensus'] === 1 ? 'Consenso (' . ($d['reviewer_name'] ?? '') . ')' : ($d['reviewer_name'] ?? 'sem revisor'),
        'role'       => in_array((int) $d['reviewer_id'], $supportIds, true) ? 'apoio (não vota)' : ((int) $d['is_consensus'] === 1 ? 'consenso' : 'revisor'),
        'decision'   => $d['decision'],
        'reason'     => $d['reason'],
        'notes'      => $d['notes'],
        'decided_at' => $d['decided_at'],
    ], $decisionsByArticle[$art['id']] ?? []);
    $art['decisions_str'] = implode(' | ', array_map(fn($d) =>
        $phaseLabel[$d['phase']] . ' – ' . $d['reviewer'] . ': ' . ($decLabel[$d['decision']] ?? $d['decision'])
        . ($d['reason'] ? ' (' . $d['reason'] . ')' : '') . ' em ' . $d['decided_at'], $art['decisions']));

    $ai = $aiByArticle[$art['id']] ?? null;
    $art['ai'] = $ai ? [
        'suggestion'     => $ai['suggestion'],
        'criterion'      => $ai['criterion'],
        'justification'  => $ai['justification'],
        'provider'       => $ai['provider'],
        'model'          => $ai['model'],
        'prompt_version' => $ai['prompt_version'],
        'created_at'     => $ai['created_at'],
    ] : null;

    $q = $qualityByArticle[$art['id']] ?? [];
    $art['quality'] = array_map(fn($r) => ['instrument' => $r['instrument'], 'question' => $r['question'],
        'answer' => $r['answer'], 'notes' => $r['notes']], $q);
    $art['quality_str'] = $q ? ($q[0]['instrument'] . ': ' . implode('; ', array_map(fn($r) =>
        ($r['sort_order'] ?: '') . ($r['sort_order'] ? '. ' : '') . ($qLabel[$r['answer']] ?? $r['answer']), $q))) : '';
    $yes = count(array_filter($q, fn($r) => $r['answer'] === 'yes'));
    $applicable = count(array_filter($q, fn($r) => $r['answer'] !== 'na'));
    $art['quality_score'] = $q ? "$yes/$applicable" : '';
}
unset($art);

$filenameSuffix = $sourceId && !empty($articles[0]['source_name'])
    ? preg_replace('/[^a-zA-Z0-9_-]/', '_', $articles[0]['source_name'])
    : ($format === 'package' ? 'registro_completo' : $scope);
$filename = 'BaseRef_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', mb_substr($project['title'], 0, 80)) . '_' . $filenameSuffix;

$statusLabel = ['identified' => 'identificado', 'screened' => 'em triagem', 'eligible' => 'aprovado na triagem',
                'included' => 'incluído', 'excluded' => 'excluído'];

$csvHeader = [
    'ID','Título','Autores','Ano','Periódico','Volume','Número','Páginas',
    'DOI','URL','ISSN','Tipo','Idioma','Editora','Citações','Open Access',
    'Base','Status','Fase da exclusão','Motivo de exclusão','Observação da decisão','Data da decisão final',
    'Decisões dos revisores','Sugestão da IA','Critério citado pela IA','Modelo da IA',
    'Avaliação de qualidade','Pontuação de qualidade (sim/aplicáveis)','Palavras-chave','Resumo'
];
$csvRow = function (array $art) use ($statusLabel, $aiLabel): array {
    return [
        $art['id'], $art['title'], $art['authors_str'], $art['year'], $art['journal'],
        $art['volume'], $art['issue'], $art['pages'], $art['doi'], $art['url'], $art['issn'],
        $art['document_type'], $art['language'], $art['publisher'], $art['cited_by'],
        $art['open_access'] ? 'Sim' : 'Não', $art['source_name'],
        ($art['is_duplicate'] ? 'duplicata' : ($statusLabel[$art['status']] ?? $art['status'])),
        $art['exclusion_phase'], $art['exclusion_reason'], $art['decision_notes'], $art['final_decided_at'],
        $art['decisions_str'],
        $art['ai'] ? ($aiLabel[$art['ai']['suggestion']] ?? $art['ai']['suggestion']) : '',
        $art['ai']['criterion'] ?? '',
        $art['ai'] ? trim($art['ai']['provider'] . ' / ' . $art['ai']['model']) : '',
        $art['quality_str'], $art['quality_score'], $art['keywords_str'], $art['abstract'],
    ];
};

/** Writes CSV rows (UTF-8 with BOM, opens correctly in Excel) to a resource. */
function writeCsv($out, array $header, iterable $rows): void
{
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, $header);
    foreach ($rows as $r) fputcsv($out, $r);
}

// -----------------------------------------------------------------
// CSV
// -----------------------------------------------------------------
if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
    header('Cache-Control: no-cache');
    $out = fopen('php://output', 'w');
    writeCsv($out, $csvHeader, array_map($csvRow, $articles));
    fclose($out);
    exit;
}

// -----------------------------------------------------------------
// BibTeX
// -----------------------------------------------------------------

/** Surname of the first author, for the key: "Gross, Rafael" -> Gross; "Rafael Gross" -> Gross. */
function bibFirstSurname(string $authorsStr): string
{
    if ($authorsStr === '') return '';
    $first = trim(explode(' and ', $authorsStr)[0]);
    if (strpos($first, ',') !== false) {
        $surname = trim(explode(',', $first, 2)[0]);
    } else {
        $parts = preg_split('/\s+/', $first, -1, PREG_SPLIT_NO_EMPTY);
        $surname = end($parts) ?: '';
    }
    $ascii = function_exists('transliterator_transliterate')
        ? transliterator_transliterate('Any-Latin; Latin-ASCII', $surname)
        : (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $surname) ?: $surname);
    return preg_replace('/[^a-zA-Z0-9]/', '', (string) $ascii);
}

/** BibTeX type from the document type of the databases (Scopus, WoS, RIS, PubMed...). */
function bibEntryType(?string $docType): string
{
    $t = strtolower(trim((string) $docType));
    if ($t === '') return 'article';
    $map = [
        'article' => 'article', 'journal article' => 'article', 'review' => 'article', 'jour' => 'article',
        'article in press' => 'article', 'early access' => 'article', 'letter' => 'article',
        'editorial' => 'article', 'note' => 'article', 'short survey' => 'article', 'data paper' => 'article',
        'erratum' => 'article', 'journal' => 'article',
        'conference paper' => 'inproceedings', 'proceedings paper' => 'inproceedings', 'conference' => 'inproceedings',
        'conference review' => 'inproceedings', 'inproceedings' => 'inproceedings', 'conf' => 'inproceedings',
        'cpaper' => 'inproceedings', 'meeting abstract' => 'inproceedings',
        'book' => 'book', 'edited book' => 'book', 'book chapter' => 'incollection', 'chapter' => 'incollection',
        'incollection' => 'incollection', 'chap' => 'incollection',
        'thesis' => 'phdthesis', 'phdthesis' => 'phdthesis', 'dissertation' => 'phdthesis',
        'masters thesis' => 'mastersthesis', 'mastersthesis' => 'mastersthesis',
        'report' => 'techreport', 'technical report' => 'techreport', 'techreport' => 'techreport', 'rprt' => 'techreport',
        'preprint' => 'misc', 'dataset' => 'misc', 'misc' => 'misc', 'web page' => 'misc',
    ];
    if (isset($map[$t])) return $map[$t];
    foreach (['conference' => 'inproceedings', 'proceeding' => 'inproceedings', 'chapter' => 'incollection',
              'thesis' => 'phdthesis', 'report' => 'techreport', 'book' => 'book', 'article' => 'article',
              'review' => 'article', 'journal' => 'article'] as $needle => $type) {
        if (strpos($t, $needle) !== false) return $type;
    }
    return 'misc';
}

if ($format === 'bibtex') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.bib"');
    header('Cache-Control: no-cache');

    $usedKeys = [];
    foreach ($articles as $art) {
        $type = bibEntryType($art['document_type'] ?? '');

        // Key: surname + year, with a/b/c when repeated (Gross2026, Gross2026a...)
        $surname = bibFirstSurname($art['authors_str']);
        $base = ($surname !== '' ? $surname : 'anon') . ($art['year'] ?? '');
        if ($surname === '' && empty($art['year'])) $base = 'ref' . $art['id'];
        $key = $base;
        $lk  = strtolower($base);
        if (isset($usedKeys[$lk])) {
            // next free suffix: a..z, then 26, 27... (one counter per key)
            do {
                $i = $usedKeys[$lk]++;
                $key = $base . ($i < 26 ? chr(97 + $i) : $i);
            } while (isset($usedKeys[strtolower($key)]));
        } else {
            $usedKeys[$lk] = 0;
        }
        $usedKeys[strtolower($key)] = $usedKeys[strtolower($key)] ?? 0;

        echo "@{$type}{{$key},\n";
        $printField = function (string $name, $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                // unbalanced braces would break the whole file; those of formulas ($\mathbf{R}$) stay
                $depth = 0;
                foreach (str_split(preg_replace('/[^{}]/', '', $value)) as $ch) {
                    $depth += $ch === '{' ? 1 : ($ch === '}' ? -1 : 0);
                    if ($depth < 0) break;
                }
                if ($depth !== 0) $value = str_replace(['{', '}'], '', $value);
                echo "  {$name} = {" . $value . "},\n";
            }
        };

        $venueField = ['inproceedings' => 'booktitle', 'incollection' => 'booktitle'][$type] ?? 'journal';
        $printField('author',  $art['authors_str']);
        $printField('title',   $art['title']);
        $printField('year',    $art['year']);
        if (in_array($type, ['article', 'inproceedings', 'incollection', 'misc'], true)) {
            $printField($venueField, $art['journal']);
        } elseif (in_array($type, ['phdthesis', 'mastersthesis'], true)) {
            $printField('school', $art['journal'] ?: $art['publisher']);
        } elseif ($type === 'techreport') {
            $printField('institution', $art['journal'] ?: $art['publisher']);
        }
        $printField('volume',  $art['volume']);
        $printField('number',  $art['issue']);
        $printField('pages',   $art['pages'] ?: $art['article_number']);
        $printField('doi',     $art['doi']);
        $printField('url',     $art['url']);
        $printField('issn',    $art['issn']);
        $printField('isbn',    $art['isbn']);
        $printField('publisher', $art['publisher']);
        $printField('keywords',  $art['keywords_str']);
        $printField('abstract',  $art['abstract']);
        echo "}\n\n";
    }
    exit;
}

// -----------------------------------------------------------------
// JSON
// -----------------------------------------------------------------
$jsonArticle = fn($a) => [
    'id'            => $a['id'],
    'title'         => $a['title'],
    'authors'       => $a['authors_str'],
    'year'          => $a['year'],
    'journal'       => $a['journal'],
    'volume'        => $a['volume'],
    'issue'         => $a['issue'],
    'pages'         => $a['pages'],
    'doi'           => $a['doi'],
    'url'           => $a['url'],
    'issn'          => $a['issn'],
    'document_type' => $a['document_type'],
    'language'      => $a['language'],
    'publisher'     => $a['publisher'],
    'cited_by'      => $a['cited_by'],
    'open_access'   => (bool) $a['open_access'],
    'source'        => $a['source_name'],
    'status'        => $a['is_duplicate'] ? 'duplicate' : $a['status'],
    'duplicate_of'  => $a['is_duplicate'] ? $a['duplicate_of'] : null,
    'exclusion'     => $a['exclusion_phase'] !== '' ? [
        'phase'  => $a['exclusion_phase'],
        'reason' => $a['exclusion_reason'],
        'notes'  => $a['decision_notes'],
    ] : null,
    'final_decided_at' => $a['final_decided_at'] ?: null,
    'decisions'     => $a['decisions'],
    'ai_suggestion' => $a['ai'],
    'quality'       => $a['quality'] ? ['score' => $a['quality_score'], 'answers' => $a['quality']] : null,
    'keywords'      => $a['keywords_str'],
    'abstract'      => $a['abstract'],
];

if ($format === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.json"');

    echo json_encode([
        'project'     => $project['title'],
        'exported_at' => date('Y-m-d H:i:s'),
        'scope'       => $scope,
        'blinded_export' => !$canSeeOthers,
        'total'       => count($articles),
        'articles'    => array_map($jsonArticle, $articles),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// -----------------------------------------------------------------
// Package: full review record (ZIP)
// -----------------------------------------------------------------
if ($format === 'package') {
    if (!class_exists('ZipArchive')) {
        header('Content-Type: application/json');
        echo json_encode(['error' => true, 'message' => 'Servidor sem suporte a ZIP']);
        exit;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'brpkg');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);

    $csvString = function (array $header, array $rows): string {
        $h = fopen('php://temp', 'w+');
        writeCsv($h, $header, $rows);
        rewind($h);
        $s = stream_get_contents($h);
        fclose($h);
        return $s;
    };
    $userNames = [];
    foreach ($pdo->query("SELECT u.id, u.name FROM users u WHERE u.id IN (
            SELECT user_id FROM projects WHERE id = " . (int) $projectId . "
            UNION SELECT user_id FROM project_members WHERE project_id = " . (int) $projectId . ")") as $u) {
        $userNames[(int) $u['id']] = $u['name'];
    }
    $members = [];
    foreach ($pdo->query("SELECT user_id, role FROM project_members WHERE project_id = " . (int) $projectId) as $m) {
        $members[] = ['name' => $userNames[(int) $m['user_id']] ?? ('#' . $m['user_id']),
                      'role' => $m['role'] === 'support' ? 'apoio (não vota)' : 'revisor cego'];
    }

    // 1) Protocol
    $criteria = function ($v) {
        $d = json_decode((string) $v, true);
        return is_array($d) ? $d : ((string) $v !== '' ? [(string) $v] : []);
    };
    $sources = $pdo->prepare("SELECT * FROM search_sources WHERE project_id = ? ORDER BY imported_at, id");
    $sources->execute([$projectId]);
    $sources = $sources->fetchAll();
    $statusCount = array_count_values(array_map(fn($a) => $a['is_duplicate'] ? 'duplicate' : $a['status'], $articles));
    $protocol = [
        'project'            => $project['title'],
        'objective'          => $project['objective'],
        'description'        => $project['description'],
        'protocol_registry'  => $project['protocol_registry'] ?? null,
        'protocol_version'   => $project['protocol_version'] ?? null,
        'protocol_url'       => $project['protocol_url'] ?? null,
        'inclusion_criteria' => $criteria($project['inclusion_criteria']),
        'exclusion_criteria' => $criteria($project['exclusion_criteria']),
        'search_period'      => [$project['search_period_start'], $project['search_period_end']],
        'screening_mode'     => $mode === 'dual' ? 'dupla-cega (dois revisores)' : 'revisor único',
        'owner'              => $userNames[$ownerId] ?? null,
        'members'            => $members,
        'searches'           => array_map(fn($s) => [
            'database' => $s['name'], 'type' => $s['source_type'], 'search_string' => $s['search_string'],
            'filters' => $s['search_filters'] ?? null, 'search_date' => $s['search_date'],
            'file' => $s['file_name'], 'records_imported' => (int) $s['total_imported'],
        ], $sources),
        'record_counts'      => $statusCount + ['total' => count($articles)],
        'exported_at'        => date('Y-m-d H:i:s'),
        'exported_by'        => $apiUser['name'] ?? '',
        'blinded_export'     => !$canSeeOthers,
        'software'           => 'BaseRef (https://baseref.com.br)',
    ];
    $zip->addFromString('protocolo.json', json_encode($protocol, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

    // 2) Searches per database
    $zip->addFromString('buscas.csv', $csvString(
        ['Base', 'Tipo', 'String de busca', 'Filtros', 'Data da busca', 'Arquivo', 'Registros importados'],
        array_map(fn($s) => [$s['name'], $s['source_type'], $s['search_string'], $s['search_filters'] ?? '',
            $s['search_date'], $s['file_name'], $s['total_imported']], $sources)
    ));

    // 3) Every record, including duplicates, with its outcome
    $zip->addFromString('registros.csv', $csvString($csvHeader, array_map($csvRow, $articles)));

    // 4) Excluded records with reason
    $excluded = array_filter($articles, fn($a) => !$a['is_duplicate'] && $a['status'] === 'excluded');
    $zip->addFromString('excluidos.csv', $csvString(
        ['ID', 'Título', 'Autores', 'Ano', 'DOI', 'Fase da exclusão', 'Motivo de exclusão', 'Observação', 'Data'],
        array_map(fn($a) => [$a['id'], $a['title'], $a['authors_str'], $a['year'], $a['doi'],
            $a['exclusion_phase'], $a['exclusion_reason'], $a['decision_notes'], $a['final_decided_at']], $excluded)
    ));

    // 5) Current decisions of each reviewer
    $decRows = [];
    foreach ($articles as $a) foreach ($a['decisions'] as $d) {
        $decRows[] = [$a['id'], $phaseLabel[$d['phase']], $d['reviewer'], $d['role'],
            $decLabel[$d['decision']] ?? $d['decision'], $d['reason'], $d['notes'], $d['decided_at']];
    }
    $zip->addFromString('decisoes.csv', $csvString(
        ['ID do registro', 'Fase', 'Revisor', 'Papel', 'Decisão', 'Motivo', 'Observação', 'Data'], $decRows));

    // 6) Vote history (every vote cast, changed or undone)
    ensureDecisionHistoryTable($pdo);
    $hist = $pdo->prepare("
        SELECT h.*, er.reason FROM screening_decision_history h
        JOIN articles a ON a.id = h.article_id
        LEFT JOIN exclusion_reasons er ON er.id = h.reason_id
        WHERE a.project_id = ? ORDER BY h.created_at, h.id
    ");
    $hist->execute([$projectId]);
    $histRows = [];
    foreach ($hist->fetchAll() as $h) {
        $own = $h['reviewer_id'] === null || (int) $h['reviewer_id'] === $userId;
        if (!$canSeeOthers && !$own && !(int) $h['is_consensus']) continue;
        $histRows[] = [$h['article_id'], $phaseLabel[$h['phase']],
            ((int) $h['is_consensus'] ? 'Consenso (' : '') . ($userNames[(int) $h['reviewer_id']] ?? ('#' . $h['reviewer_id'])) . ((int) $h['is_consensus'] ? ')' : ''),
            $h['action'] === 'undo' ? 'desfez o voto' : 'votou',
            $h['decision'] ? ($decLabel[$h['decision']] ?? $h['decision']) : '', $h['reason'], $h['notes'], $h['created_at']];
    }
    $zip->addFromString('historico_votos.csv', $csvString(
        ['ID do registro', 'Fase', 'Revisor', 'Ação', 'Decisão', 'Motivo', 'Observação', 'Data'], $histRows));

    // 7) AI suggestions x official human decision at screening
    $aiOut = [];
    $agree = $disagree = $undefined = 0;
    foreach ($aiRows as $s) {
        $off = officialDecision($allDecisions[$s['article_id']] ?? [], 'screening', $mode, $ownerId, $supportIds);
        $human = $off['decision'] ?? '';
        if ($s['suggestion'] === 'insufficient_information' || !in_array($human, ['include', 'exclude'], true)) {
            $match = 'sem comparação'; $undefined++;
        } elseif ($s['suggestion'] === $human) {
            $match = 'concorda'; $agree++;
        } else {
            $match = 'discorda'; $disagree++;
        }
        $aiOut[] = [$s['article_id'], $aiLabel[$s['suggestion']] ?? $s['suggestion'], $s['criterion'], $s['justification'],
            $s['evidence'], $s['evidence_verified'] ? 'sim' : 'não', $s['provider'], $s['model'], $s['prompt_version'],
            $s['created_at'], $human ? ($decLabel[$human] ?? $human) : '', $match];
    }
    $zip->addFromString('sugestoes_ia.csv', $csvString(
        ['ID do registro', 'Sugestão da IA', 'Critério', 'Justificativa', 'Trecho citado', 'Trecho conferido no resumo',
         'Provedor', 'Modelo', 'Versão do prompt', 'Data', 'Decisão humana oficial (triagem)', 'Concordância'], $aiOut));

    // 8) Quality assessment
    $zip->addFromString('qualidade.csv', $csvString(
        ['ID do registro', 'Instrumento', 'Nº', 'Pergunta', 'Resposta', 'Observação', 'Data'],
        array_map(fn($q) => [$q['article_id'], $q['instrument'], $q['sort_order'], $q['question'],
            $qLabel[$q['answer']] ?? $q['answer'], $q['notes'], $q['updated_at']], $qualityRows)
    ));

    // 9) Duplicate pairs
    $dups = $pdo->prepare("SELECT article_id_1, article_id_2, match_type, match_score, status, canonical_id, reviewed_at
                           FROM duplicates WHERE project_id = ? AND status <> 'pending' ORDER BY id");
    $dups->execute([$projectId]);
    $zip->addFromString('duplicatas.csv', $csvString(
        ['Registro 1', 'Registro 2', 'Tipo de correspondência', 'Similaridade (%)', 'Situação', 'Registro mantido', 'Data'],
        array_map(fn($d) => [$d['article_id_1'], $d['article_id_2'], $d['match_type'], $d['match_score'],
            ['confirmed' => 'confirmada', 'rejected' => 'rejeitada'][$d['status']] ?? $d['status'],
            $d['canonical_id'], $d['reviewed_at']], $dups->fetchAll())
    ));

    // 10) Read-me
    $nAi = count($aiRows);
    $readme = "REGISTRO COMPLETO DA REVISÃO — BaseRef\n"
        . "Projeto: {$project['title']}\n"
        . "Exportado em " . date('d/m/Y H:i') . " por " . ($apiUser['name'] ?? '') . "\n\n"
        . "protocolo.json        objetivo, critérios, registro e versão do protocolo, modo de triagem, equipe e buscas\n"
        . "buscas.csv            string de busca, filtros, data e nº de registros de cada base\n"
        . "registros.csv         todos os registros (inclusive duplicatas) com status e desfecho\n"
        . "excluidos.csv         excluídos na triagem e na elegibilidade, com fase, motivo e data\n"
        . "decisoes.csv          voto atual de cada revisor (e consensos), com motivo e data\n"
        . "historico_votos.csv   cada voto dado, alterado ou desfeito, em ordem cronológica\n"
        . "                      (registrado a partir de dez/2026; votos anteriores aparecem só em decisoes.csv)\n"
        . "sugestoes_ia.csv      sugestões da IA com modelo, versão do prompt e concordância com a decisão humana\n"
        . "qualidade.csv         respostas do instrumento de avaliação de qualidade (CASP/JBI)\n"
        . "duplicatas.csv        pares de duplicatas confirmados ou rejeitados\n\n"
        . "IA na triagem: $nAi sugestões; concorda $agree, discorda $disagree, sem comparação $undefined"
        . " (sugestão 'informação insuficiente' ou artigo sem decisão humana definida).\n"
        . "A IA só sugere; toda decisão registrada é humana.\n"
        . (!$canSeeOthers ? "\nExportação de revisor cego: só traz as decisões de quem exportou e os consensos.\n" : '');
    $zip->addFromString('LEIAME.txt', $readme);

    $zip->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $filename . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: no-cache');
    readfile($tmp);
    @unlink($tmp);
    exit;
}

header('Content-Type: application/json');
echo json_encode(['error' => true, 'message' => "Formato '{$format}' não suportado. Use: csv, bibtex, json, package"]);
