<?php
declare(strict_types=1);

function replaceExactly(string $path, string $old, string $new): void
{
    $source = file_get_contents($path);
    if ($source === false || substr_count($source, $old) !== 1) {
        throw new RuntimeException("Unexpected root-fix context: $path");
    }
    file_put_contents($path, str_replace($old, $new, $source));
}

if (($argv[1] ?? '') === 'fix') {
    $filter = 'packages/addressing/src/Support/AddressLineFilter.php';
    replaceExactly($filter, '@return array<string>', '@return list<string>');
    replaceExactly($filter, 'return array_filter(', 'return array_values(array_filter(');
    replaceExactly($filter, "        );\n", "        ));\n");
    $format = 'packages/addressing/src/Features/AddressFormatting/Actions/FormatAddressAction.php';
    replaceExactly($format, 'array_values(AddressLineFilter::present([', 'AddressLineFilter::present([');
    replaceExactly($format, "        ]));\n", "        ]);\n");
    $test = 'tests/src/Addressing/Support/AddressLineFilterTest.php';
    replaceExactly($test, "['0', 3 => 'Main St']", "['0', 'Main St']");
    require $filter;
    if (\AIArmada\Addressing\Support\AddressLineFilter::present(['0', null, '', 'Main St']) !== ['0', 'Main St']) {
        throw new RuntimeException('AddressLineFilter contract smoke test failed');
    }
    echo "ADDRESS_LINE_FILTER_SMOKE=PASS\n";
    exit;
}

function eligible(string $path): bool
{
    return ($path === 'monorepo-builder.php' || preg_match('~^(packages|tests|demo)/.*\.php$~D', $path))
        && !str_ends_with($path, '.blade.php')
        && !str_starts_with($path, 'demo/public/')
        && !preg_match('~(?:^|/)(vendor|node_modules)/~', $path);
}

function signature(string $source): array
{
    $signature = [];
    foreach (token_get_all($source) as $token) {
        if (is_string($token)) {
            $signature[] = $token;
        } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
            $signature[] = [$token[0], $token[1]];
        }
    }
    return $signature;
}

function docs(string $source): array
{
    return array_values(array_map(
        static fn (array $token): string => $token[1],
        array_filter(token_get_all($source), static fn ($token): bool => is_array($token) && $token[0] === T_DOC_COMMENT),
    ));
}

function blocks(string $source): array
{
    $tokens = token_get_all($source);
    $blocks = [];
    $offset = 0;
    $lastIndex = null;
    $attribute = 0;
    $heredoc = false;
    $quoted = false;
    foreach ($tokens as $index => $token) {
        $text = is_array($token) ? $token[1] : $token;
        $start = $offset;
        $offset += strlen($text);
        if (is_array($token) && $token[0] === T_ATTRIBUTE) {
            $attribute++;
        } elseif ($attribute > 0 && $token === '[') {
            $attribute++;
        } elseif ($attribute > 0 && $token === ']') {
            $attribute--;
        }
        if (is_array($token) && $token[0] === T_START_HEREDOC) {
            $heredoc = true;
        } elseif (is_array($token) && $token[0] === T_END_HEREDOC) {
            $heredoc = false;
        } elseif (!$heredoc && ($token === '"' || $token === chr(96))) {
            $quoted = !$quoted;
        }
        if (!is_array($token) || $token[0] !== T_COMMENT) {
            continue;
        }
        $line = $token[2];
        $lines = substr_count(rtrim($text, "\r\n"), "\n") + 1;
        $previous = $blocks === [] ? null : $blocks[array_key_last($blocks)];
        $between = $lastIndex === null ? [] : array_slice($tokens, $lastIndex + 1, $index - $lastIndex - 1);
        $merge = $previous !== null && $line === $previous['end'] + 1
            && preg_match('~^(//|#)~', $text) && preg_match('~^(//|#)~', $previous['text'])
            && count($between) === 1 && is_array($between[0]) && $between[0][0] === T_WHITESPACE
            && preg_match('~^\r?\n[ \t]*$~D', $between[0][1]);
        $protected = $attribute > 0 || $heredoc || $quoted;
        if ($merge) {
            $key = array_key_last($blocks);
            $blocks[$key]['end'] = $line + $lines - 1;
            $blocks[$key]['text'] .= "\n".$text;
            $blocks[$key]['stop'] = $offset;
            $blocks[$key]['tokens']++;
            $blocks[$key]['protected'] = $blocks[$key]['protected'] || $protected;
        } else {
            $blocks[] = [
                'line' => $line, 'end' => $line + $lines - 1, 'text' => $text,
                'start' => $start, 'stop' => $offset, 'tokens' => 1, 'protected' => $protected,
            ];
        }
        $lastIndex = $index;
    }
    return $blocks;
}

function deletion(string $source, array $block): array
{
    $start = $block['start'];
    $stop = $block['stop'];
    $before = strrpos(substr($source, 0, $start), "\n");
    $lineStart = $before === false ? 0 : $before + 1;
    $nextNewline = strpos($source, "\n", $stop);
    $lineEnd = $nextNewline === false ? strlen($source) : $nextNewline;
    $prefix = substr($source, $lineStart, $start - $lineStart);
    $suffix = substr($source, $stop, $lineEnd - $stop);
    if (preg_match('/^[ \t]*$/D', $prefix) && preg_match('/^[ \t\r]*$/D', $suffix)) {
        return [$lineStart, $nextNewline === false ? $lineEnd : $lineEnd + 1, ''];
    }
    if (preg_match('/^[ \t\r]*$/D', $suffix)) {
        while ($start > $lineStart && str_contains(" \t", $source[$start - 1])) {
            $start--;
        }
        return [$start, $stop, ''];
    }
    return [$start, $stop, ' '];
}

function cleanWhitespace(string $source, array $positions): string
{
    $tokens = token_get_all($source);
    $result = '';
    $offset = 0;
    foreach ($tokens as $index => $token) {
        $text = is_array($token) ? $token[1] : $token;
        $stop = $offset + strlen($text);
        if (is_array($token) && $token[0] === T_WHITESPACE) {
            foreach ($positions as $position) {
                if ($position < $offset || $position > $stop) {
                    continue;
                }
                if (($tokens[$index - 1] ?? null) === '{' || ($tokens[$index + 1] ?? null) === '}') {
                    $text = preg_replace('/(\r?\n)(?:[ \t]*\r?\n)+/', '$1', $text);
                } else {
                    $text = preg_replace('/(\r?\n)(?:[ \t]*\r?\n){2,}/', '$1$1', $text);
                }
                break;
            }
        }
        $result .= $text;
        $offset = $stop;
    }
    return $result;
}

$manifest = json_decode(file_get_contents('.github/scripts/temporary-no-comments-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$files = array_values(array_filter(explode("\0", shell_exec('git ls-files -z')), 'eligible'));
if (count($files) !== $manifest['files']) {
    throw new RuntimeException('Eligible file count drift');
}
$stats = ['files_scanned' => count($files), 'files_modified' => 0, 'blocks_before' => 0, 'removed_blocks' => 0, 'removed_tokens' => 0, 'removed_comment_lines' => 0, 'kept' => ['legal' => 0, 'external' => 0, 'formatter' => 0, 'config' => 0, 'rfc' => 0, 'protected' => 0], 'docblocks' => 0, 'mismatches' => 0, 'prior_files' => 0, 'prior_blocks_removed' => 0, 'prior_comment_lines_removed' => 0, 'prior_docblock_lines_removed' => 0];
$seen = [];
$changedBefore = shell_exec('git diff --name-only -z '.$manifest['base'].' HEAD -- packages tests demo monorepo-builder.php');
foreach (explode("\0", $changedBefore ?? '') as $path) {
    if (!eligible($path)) {
        continue;
    }
    $before = shell_exec('git show '.escapeshellarg($manifest['base'].':'.$path));
    $after = file_get_contents($path);
    if (!is_string($before) || $after === false || signature($before) !== signature($after)) {
        throw new RuntimeException("Prior sweep token mismatch: $path");
    }
    $stats['prior_files']++;
    $a = blocks($before);
    $b = blocks($after);
    $stats['prior_blocks_removed'] += count($a) - count($b);
    $stats['prior_comment_lines_removed'] += array_sum(array_map(static fn ($r) => $r['end'] - $r['line'] + 1, $a)) - array_sum(array_map(static fn ($r) => $r['end'] - $r['line'] + 1, $b));
    $stats['prior_docblock_lines_removed'] += substr_count(implode("\n", docs($before)), "\n") - substr_count(implode("\n", docs($after)), "\n");
}
foreach ($files as $path) {
    $source = file_get_contents($path);
    if ($source === false) {
        throw new RuntimeException("Cannot read $path");
    }
    $all = blocks($source);
    $stats['blocks_before'] += count($all);
    $stats['docblocks'] += count(docs($source));
    $edits = [];
    foreach ($all as $block) {
        $key = $block['line'];
        $entry = $manifest['keep'][$path][$key] ?? null;
        if ($entry !== null) {
            if ($entry[0] !== $block['end']) {
                throw new RuntimeException("Retained block changed: $path:$key");
            }
            $stats['kept'][$entry[1]]++;
            $seen[$path][$key] = true;
            continue;
        }
        if ($block['protected']) {
            $stats['kept']['protected']++;
            echo "PROTECTED $path:$key\n";
            continue;
        }
        $edits[] = deletion($source, $block);
        $stats['removed_blocks']++;
        $stats['removed_tokens'] += $block['tokens'];
        $stats['removed_comment_lines'] += $block['end'] - $block['line'] + 1;
    }
    if ($edits === []) {
        continue;
    }
    $result = '';
    $cursor = 0;
    $positions = [];
    foreach ($edits as [$start, $stop, $replacement]) {
        if ($start < $cursor) {
            throw new RuntimeException("Overlapping deletions: $path");
        }
        $result .= substr($source, $cursor, $start - $cursor);
        $positions[] = strlen($result);
        $result .= $replacement;
        $cursor = $stop;
    }
    $result .= substr($source, $cursor);
    $result = cleanWhitespace($result, $positions);
    if (preg_match('/\r?\n(?:[ \t]*\r?\n)+\z/', $result)) {
        $result = preg_replace('/(\r?\n)(?:[ \t]*\r?\n)+\z/', '$1', $result);
    }
    if (signature($source) !== signature($result) || docs($source) !== docs($result)) {
        $stats['mismatches']++;
        throw new RuntimeException("Non-comment token or docblock mismatch: $path");
    }
    if ($result !== $source) {
        file_put_contents($path, $result);
        $stats['files_modified']++;
    }
}
foreach ($manifest['keep'] as $path => $entries) {
    foreach ($entries as $line => $entry) {
        if (!isset($seen[$path][$line])) {
            throw new RuntimeException("Missing reviewed exception: $path:$line");
        }
    }
}
if ($stats['blocks_before'] !== $manifest['blocks'] || $stats['removed_blocks'] + array_sum($stats['kept']) !== $stats['blocks_before']) {
    throw new RuntimeException('Inventory count mismatch');
}
echo 'SWEEP_SUMMARY '.json_encode($stats, JSON_THROW_ON_ERROR)."\n";
