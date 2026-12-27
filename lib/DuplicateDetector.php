<?php
/**
 * BaseRef - Title-similarity phase of duplicate detection.
 *
 * The score is the same as before: PHP similar_text() percentage over the
 * normalized titles, pairs more than one year apart are skipped, and every
 * pair at or above the threshold is returned for human confirmation.
 *
 * What changed is how candidate pairs are found. Instead of comparing every
 * record with every other one (quadratic), titles are split into words of
 * three or more characters and, for thresholds of 75% or more, only records
 * that share enough words are compared (prefix filtering over an inverted
 * index). The share required depends on the threshold (dupMinSharedWords)
 * and was set below the smallest share observed among all pairs found by the
 * all-against-all comparison on 184 real projects (16 November 2026).
 * Below 75% some true pairs share no word at all, so every record is
 * compared, as before.
 *
 * Filters that can never discard a true match are applied as well:
 *   - the year rule (unchanged);
 *   - a length bound: similar_text() cannot exceed 200*min(la,lb)/(la+lb).
 */

/** Below this threshold every pair is compared (no word filter). */
if (!defined('DUP_WORD_FILTER_MIN_THRESHOLD')) define('DUP_WORD_FILTER_MIN_THRESHOLD', 75.0);

/**
 * Share q of the words of the longer title that a pair at or above the threshold
 * is assumed to have in common: shared words >= floor(q * max(words)).
 * Smallest share observed, as (shared+1)/max(words): 95% 0.727, 90% 0.615,
 * 85% 0.545, 80% 0.400, 75% 0.286. The values below keep a margin under those.
 */
function dupMinSharedWords(float $threshold): float
{
    if ($threshold >= 95) return 0.60;
    if ($threshold >= 90) return 0.50;
    if ($threshold >= 85) return 0.45;
    if ($threshold >= 80) return 0.33;
    return 0.23;
}

/**
 * @param array $items      list of ['id'=>int, 'year'=>mixed, 'title'=>string normalized], in the
 *                          order the pairs should be reported (article_id_1 is the earlier one)
 * @param float $threshold  minimum similarity (0-100)
 * @param array $skipPairs  set of "id1_id2" keys (id1 < id2) to skip, e.g. pairs already found by DOI
 * @param array|null $stats receives counters
 * @param bool $yearRule    true (default): pairs more than one year apart are skipped;
 *                          false: compare regardless of year (records whose year differs between databases)
 * @return array list of [id1, id2, similarity]
 */
function findTitleDuplicatePairs(array $items, float $threshold, array $skipPairs = [], ?array &$stats = null, bool $yearRule = true): array
{
    $stats = ['candidates' => 0, 'skipped_year' => 0, 'skipped_length' => 0, 'skipped_words' => 0, 'compared' => 0];
    $n = count($items);
    if ($n < 2) return [];
    $useWords = $threshold >= DUP_WORD_FILTER_MIN_THRESHOLD;
    $q = dupMinSharedWords($threshold);

    // 1. Words of each title and their document frequency in the project.
    $words = [];
    $df = [];
    $len = [];
    foreach ($items as $i => $it) {
        $t = $it['title'];
        $len[$i] = strlen($t);
        if (empty($t)) { $words[$i] = null; continue; }   // same rule as before: empty titles are not compared
        $w = [];
        foreach (explode(' ', $t) as $x) {
            if (strlen($x) >= 3) $w[$x] = true;
        }
        $words[$i] = $w;
        foreach ($w as $x => $_) $df[$x] = ($df[$x] ?? 0) + 1;
    }

    // 2. Prefix of each title: its rarest words. If two titles share at least
    //    alpha words, their prefixes of length (m - alpha + 1) must intersect.
    $prefix = [];
    $alpha = [];
    foreach ($words as $i => $w) {
        if ($w === null || !$w) { $prefix[$i] = $w === null ? null : []; $alpha[$i] = 0; continue; }
        $list = array_keys($w);
        usort($list, fn($a, $b) => ($df[$a] <=> $df[$b]) ?: strcmp((string) $a, (string) $b));
        $m = count($list);
        $alpha[$i] = max(1, (int) floor($q * $m));
        $prefix[$i] = array_slice($list, 0, $m - $alpha[$i] + 1);
    }

    // 3. Probe earlier records through the inverted index of prefixes.
    $index = [];      // word => list of earlier positions
    $noWords = [];    // earlier positions whose title has no indexable word
    $pairs = [];

    for ($j = 0; $j < $n; $j++) {
        if ($prefix[$j] === null) continue;            // empty title: never compared
        if (!$useWords || $prefix[$j] === []) {
            $cands = $j > 0 ? range(0, $j - 1) : [];   // compare with all earlier records
        } else {
            $cands = $noWords;
            foreach ($prefix[$j] as $x) {
                if (isset($index[$x])) foreach ($index[$x] as $i) $cands[] = $i;
            }
            $cands = array_unique($cands);
        }
        $stats['candidates'] += count($cands);

        $a2 = $items[$j];
        foreach ($cands as $i) {
            if ($i >= $j || $prefix[$i] === null) continue;
            $a1 = $items[$i];
            if ($yearRule && $a1['year'] && $a2['year'] && abs($a1['year'] - $a2['year']) > 1) {
                $stats['skipped_year']++;
                continue;
            }
            $la = $len[$i]; $lb = $len[$j];
            if (200.0 * min($la, $lb) / ($la + $lb) < $threshold - 1e-9) {
                $stats['skipped_length']++;
                continue;
            }
            if ($skipPairs && isset($skipPairs[$a1['id'] . '_' . $a2['id']])) continue;
            if ($useWords && $words[$i] && $words[$j]
                && count(array_intersect_key($words[$i], $words[$j])) < max($alpha[$i], $alpha[$j])) {
                $stats['skipped_words']++;
                continue;
            }
            $stats['compared']++;
            $sim = titleSimilarity($a1['title'], $a2['title']);
            if ($sim >= $threshold) $pairs[] = [$i, $j, $sim];
        }

        if ($useWords) {
            if ($prefix[$j] === []) $noWords[] = $j;
            else foreach ($prefix[$j] as $x) $index[$x][] = $j;
        }
    }

    // Report in the same order as the former nested loop (i, then j).
    usort($pairs, fn($p, $r) => ($p[0] <=> $r[0]) ?: ($p[1] <=> $r[1]));
    return array_map(fn($p) => [$items[$p[0]]['id'], $items[$p[1]]['id'], $p[2]], $pairs);
}

if (!function_exists('normalizeTitle')) {
    function normalizeTitle(string $title): string
    {
        $title = mb_strtolower($title);
        $title = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $title);
        $title = preg_replace('/\s+/', ' ', $title);
        return trim($title);
    }
}

if (!function_exists('titleSimilarity')) {
    /** Similarity between two normalized titles (0-100), PHP similar_text percentage. */
    function titleSimilarity(string $a, string $b): float
    {
        if ($a === $b) return 100.0;
        if ($a === '' || $b === '') return 0.0;
        similar_text($a, $b, $percent);
        return $percent;
    }
}
