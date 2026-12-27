<?php
/**
 * BaseRef: LaTeX/BibTeX accents to UTF-8.
 *
 * BibTeX exports bring accents as commands (Jos\'e, S\^onia, aten{\c{c}}\~{a}o).
 * Without this conversion names and titles keep the backslashes, and the ABNT/APA
 * references and the exported BibTeX lose their accents.
 *
 * latexToUtf8() is idempotent and leaves text without a backslash unchanged.
 */

if (!function_exists('latexToUtf8')) {

function latexToUtf8(?string $s): string
{
    if ($s === null || $s === '') return (string) $s;
    if (strpos($s, '\\') === false) return $s;

    // Accent + letter combinations (U+0300...)
    static $marks = [
        '`'  => "\u{0300}", "'" => "\u{0301}", '^' => "\u{0302}", '~' => "\u{0303}",
        '='  => "\u{0304}", 'u' => "\u{0306}", '.' => "\u{0307}", '"' => "\u{0308}",
        'r'  => "\u{030A}", 'H' => "\u{030B}", 'v' => "\u{030C}", 'c' => "\u{0327}",
        'k'  => "\u{0328}", 'd' => "\u{0323}", 'b' => "\u{0331}",
    ];
    // Only an accent when the accented letter exists (é, ü, ç); otherwise null
    $combine = function (string $acc, string $letter) use ($marks): ?string {
        if ($letter === '\\i') $letter = 'i';
        if ($letter === '\\j') $letter = 'j';
        $out = $letter . $marks[$acc];
        if (!class_exists('Normalizer')) return $out;
        $nfc = Normalizer::normalize($out, Normalizer::FORM_C) ?: $out;
        return mb_strlen($nfc, 'UTF-8') === 1 ? $nfc : null;
    };

    // 0) Escaped quotes around a passage (\"How to assess\") are neither umlaut nor acute
    $s = preg_replace('/(?<![A-Za-z{\\\\])\\\\(["\'])(?=[^\s{\\\\])((?:(?!\\\\\1).){1,400}?)\\\\\1(?![A-Za-z{\\\\])/s', '$1$2$1', $s) ?? $s;

    // 1) Symbol accents: \'e  \'{e}  {\'e}  \'\i
    $s = preg_replace_callback(
        '/\{?\\\\([`\'^~="\.])(?:\{\s*(\\\\[ij]|[A-Za-z])\s*\}|(\\\\[ij]|[A-Za-z]))\}?/',
        function ($m) use ($combine) {
            $letter = ($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '');
            return $combine($m[1], $letter) ?? (in_array($m[1], ['"', "'"], true) ? $m[1] . $letter : $m[0]);
        },
        $s
    );
    $s = preg_replace('/\\\\(["\'])/', '$1', $s);   // remaining escaped quotes

    // 2) Letter accents: \c{c}  \c c  \cc (braces already removed at import)  \v{s}  \H{o}  \r{a}
    $s = preg_replace_callback(
        '/\{?\\\\([cvHurkdb])(?:\s*\{\s*([A-Za-z])\s*\}|\s+([A-Za-z]))\}?/',
        function ($m) use ($combine) {
            $letter = ($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '');
            return $letter === '' ? $m[0] : ($combine($m[1], $letter) ?? $m[0]);
        },
        $s
    );
    // Joined form without braces only for the cedilla (\cc, \cC, \cs), the only common one;
    // for other letters it would be ambiguous with commands (\url, \bf).
    $s = preg_replace_callback(
        '/\{?\\\\c([cCsStT])\}?/',
        fn($m) => $combine('c', $m[1]) ?? $m[0],
        $s
    );

    // 3) Special letters and escaped symbols
    static $special = [
        '\\ss' => 'ß', '\\ae' => 'æ', '\\AE' => 'Æ', '\\oe' => 'œ', '\\OE' => 'Œ',
        '\\aa' => 'å', '\\AA' => 'Å', '\\o' => 'ø', '\\O' => 'Ø', '\\l' => 'ł', '\\L' => 'Ł',
        '\\i' => 'ı', '\\j' => 'ȷ',
    ];
    $s = preg_replace_callback(
        '/\{?\\\\(ss|ae|AE|oe|OE|aa|AA|o|O|l|L|i|j)(?![a-zA-Z])\s?\}?/',
        fn($m) => $special['\\' . $m[1]],
        $s
    );
    $s = preg_replace('/\\\\([&%$#_{}])/', '$1', $s);
    $s = strtr($s, [
        '\\textquoteright' => '’', '\\textquoteleft' => '‘', '\\textquotedblright' => '”',
        '\\textquotedblleft' => '“', '\\textendash' => '–', '\\textemdash' => '—',
        '\\textless' => '<', '\\textgreater' => '>',
    ]);

    // 4) Braces left by converted commands; text with a formula ($\mathbf{R}$) stays as it is
    if (strpos($s, '\\') === false) $s = str_replace(['{', '}'], '', $s);
    return preg_replace('/\s+/u', ' ', $s) ?? $s;   // not UTF-8: keep
}

}
