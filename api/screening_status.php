<?php
/**
 * PRISMA-SLR - Status efetivo do artigo a partir das decisões de triagem.
 * Compartilhado entre api/screening.php e api/kappa.php (resolução de consenso).
 */

/**
 * Calcula o status do artigo com base nas decisões registradas
 */
function computeArticleStatusShared(PDO $pdo, int $articleId): string
{
    // Modo de triagem do projeto e dono (para desempate em modo single)
    $stmt = $pdo->prepare("
        SELECT p.screening_mode, p.user_id AS owner_id FROM projects p
        JOIN articles a ON a.project_id = p.id WHERE a.id = ?
    ");
    $stmt->execute([$articleId]);
    $projectRow = $stmt->fetch();
    $mode    = $projectRow['screening_mode'] ?: 'single';
    $ownerId = (int) ($projectRow['owner_id'] ?? 0);

    $stmt = $pdo->prepare("
        SELECT phase, decision, reviewer_id, is_consensus
        FROM screening_decisions WHERE article_id = ?
    ");
    $stmt->execute([$articleId]);
    $rows = $stmt->fetchAll();

    // Revisores de apoio não votam: suas decisões não contam para acordo, conflito nem status
    $stmt = $pdo->prepare("
        SELECT pm.user_id FROM project_members pm
        JOIN articles a ON a.project_id = pm.project_id
        WHERE a.id = ? AND pm.role = 'support'
    ");
    $stmt->execute([$articleId]);
    $supportIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if ($supportIds) {
        $rows = array_values(array_filter($rows, fn($r) => !in_array((int) $r['reviewer_id'], $supportIds, true)));
    }

    // Decisão efetiva por fase: consenso > acordo entre 2+ revisores (dual) > decisão única (single)
    $decisions = [];
    foreach (['screening', 'eligibility'] as $ph) {
        $phaseRows = array_values(array_filter($rows, fn($r) => $r['phase'] === $ph));
        if (empty($phaseRows)) continue;

        $consensus = array_values(array_filter($phaseRows, fn($r) => (int) $r['is_consensus'] === 1));
        if (!empty($consensus)) {
            $decisions[$ph] = $consensus[0]['decision'];
            continue;
        }
        $individual = array_values(array_filter($phaseRows, fn($r) => (int) $r['is_consensus'] === 0));
        if ($mode === 'dual') {
            $unique = array_unique(array_column($individual, 'decision'));
            if (count($individual) >= 2 && count($unique) === 1) {
                $decisions[$ph] = $unique[0];           // acordo
            } elseif (count($individual) >= 2) {
                $decisions[$ph] = 'conflict';           // aguarda resolução
            }
            // 1 decisão apenas: aguarda o segundo revisor
        } elseif (!empty($individual)) {
            // Modo single com mais de um revisor divergindo: a decisão do dono
            // do projeto prevalece como oficial (demais votos ficam registrados,
            // mas não determinam o status sozinhos — resolução formal por
            // consenso continua disponível na página de Concordância).
            $ownerDecision = array_values(array_filter(
                $individual, fn($r) => (int) $r['reviewer_id'] === $ownerId
            ));
            $decisions[$ph] = $ownerDecision[0]['decision'] ?? $individual[0]['decision'];
        }
    }

    // Conflito não avança o artigo
    if (($decisions['screening']   ?? '') === 'conflict') return 'screened';

    // Excluído em alguma fase
    if (($decisions['screening']   ?? '') === 'exclude') return 'excluded';
    if (($decisions['eligibility'] ?? '') === 'exclude') return 'excluded';

    // Incluído na elegibilidade
    if (($decisions['eligibility'] ?? '') === 'include') return 'included';

    // Passou pela triagem
    if (($decisions['screening'] ?? '') === 'include') return 'eligible';

    // Passou pela triagem com incerteza
    if (($decisions['screening'] ?? '') === 'uncertain') return 'screened';

    return 'screened';
}

/**
 * Vote history (append-only). screening_decisions keeps only the current vote of each
 * reviewer; every vote cast, changed or undone is stored here with its date, to document
 * the independence of the screening (who voted what and when).
 */
function ensureDecisionHistoryTable(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS screening_decision_history (
        id INT AUTO_INCREMENT PRIMARY KEY,
        article_id INT NOT NULL,
        reviewer_id INT NULL,
        is_consensus TINYINT(1) NOT NULL DEFAULT 0,
        phase ENUM('screening','eligibility') NOT NULL,
        action ENUM('vote','undo') NOT NULL DEFAULT 'vote',
        decision ENUM('include','exclude','uncertain') NULL,
        reason_id INT NULL,
        notes TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_article (article_id),
        KEY idx_reviewer (reviewer_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $done = true;
}

function logDecisionHistory(PDO $pdo, int $articleId, ?int $reviewerId, string $phase, string $action,
                            ?string $decision = null, ?int $reasonId = null, ?string $notes = null, bool $consensus = false): void
{
    try {
        ensureDecisionHistoryTable($pdo);
        $pdo->prepare("INSERT INTO screening_decision_history
                       (article_id, reviewer_id, is_consensus, phase, action, decision, reason_id, notes)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$articleId, $reviewerId, $consensus ? 1 : 0, $phase, $action, $decision, $reasonId, $notes]);
    } catch (Throwable $e) {
        // The history never prevents the vote from being saved
        error_log('BaseRef decision history: ' . $e->getMessage());
    }
}

/** Decision behind the official status in a phase (same rule as computeArticleStatusShared). */
function officialDecision(array $rows, string $phase, string $mode, int $ownerId, array $supportIds): ?array
{
    $rows = array_values(array_filter($rows, fn($r) => $r['phase'] === $phase
        && !in_array((int) $r['reviewer_id'], $supportIds, true)));
    if (!$rows) return null;
    foreach ($rows as $r) if ((int) $r['is_consensus'] === 1) return $r;
    $ind = array_values(array_filter($rows, fn($r) => (int) $r['is_consensus'] === 0));
    if (!$ind) return null;
    if ($mode === 'dual') {
        if (count($ind) < 2) return null;
        $u = array_unique(array_column($ind, 'decision'));
        if (count($u) !== 1) return null;
        usort($ind, fn($a, $b) => strcmp((string) $b['decided_at'], (string) $a['decided_at']));
        return $ind[0];   // agreement: date of the last vote
    }
    foreach ($ind as $r) if ((int) $r['reviewer_id'] === $ownerId) return $r;
    return $ind[0];
}

/**
 * SQL fragment (alias "a"): approved at screening = went to full text, including records
 * excluded later at eligibility. A record officially excluded at screening is left out,
 * even if someone also voted on it at eligibility.
 */
function passedScreeningSql(PDO $pdo, int $projectId): string
{
    $stmt = $pdo->prepare("SELECT screening_mode, user_id FROM projects WHERE id = ?");
    $stmt->execute([$projectId]);
    $p = $stmt->fetch() ?: [];
    $stmt = $pdo->prepare("SELECT user_id FROM project_members WHERE project_id = ? AND role = 'support'");
    $stmt->execute([$projectId]);
    $support = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $stmt = $pdo->prepare("
        SELECT sd.article_id, sd.phase, sd.decision, sd.reviewer_id, sd.is_consensus, sd.decided_at
        FROM screening_decisions sd JOIN articles a ON a.id = sd.article_id
        WHERE a.project_id = ? AND a.status = 'excluded' AND a.is_duplicate = 0
        ORDER BY sd.decided_at, sd.id
    ");
    $stmt->execute([$projectId]);
    $rows = [];
    foreach ($stmt->fetchAll() as $r) $rows[(int) $r['article_id']][] = $r;

    $ids = [];
    foreach ($rows as $id => $list) {
        $of = fn(string $phase) => officialDecision($list, $phase, $p['screening_mode'] ?? 'single',
                                                    (int) ($p['user_id'] ?? 0), $support)['decision'] ?? '';
        if ($of('screening') !== 'exclude' && $of('eligibility') === 'exclude') $ids[] = $id;
    }
    return "(a.status IN ('eligible','included')" . ($ids ? ' OR a.id IN (' . implode(',', $ids) . ')' : '') . ')';
}
