<?php

/** Translate text slots in DokuWiki instructions while retaining the source markup. */
final class ElogTranslationDocument
{
    public const CHUNK_SIZE = 8;
    public const PROMPT_VERSION = '2';

    public string $hash;
    public string $title;
    public string $body;
    private ?array $instructions = null;
    private array $slots = [];
    private array $markers = [];

    public function __construct(private string $id, array $entry)
    {
        $this->title = $entry['subject'] ?: (p_get_metadata($id, 'title') ?: noNS($id));
        $this->body = $entry['leading_heading'] !== '' && $entry['leading_heading'] !== $this->title
            ? $entry['wikitext']
            : $entry['content'];
        $this->hash = hash('sha256', serialize([$this->title, $this->body]));
    }

    /** Lightweight script-based source language guess to avoid auto-translating into the same language. */
    public function detectLanguage(): ?string
    {
        $sample = $this->title . "\n" . $this->body;
        $hangul = preg_match_all('/\p{Hangul}/u', $sample);
        $kana = preg_match_all('/[\p{Hiragana}\p{Katakana}]/u', $sample);
        $latin = preg_match_all('/[A-Za-z]/', $sample);
        if ($hangul >= 4 && $hangul >= $kana) return 'ko';
        if ($kana >= 4) return 'ja';
        if ($latin >= 10 && $hangul === 0 && $kana === 0) return 'en';
        return null;
    }

    private function prepare(): void
    {
        if ($this->instructions !== null) return;
        $this->instructions = $this->inPage(fn () => p_get_instructions($this->body)) ?: [];
        $this->collectSlots($this->instructions, []);
    }

    private function collectSlots(array $instructions, array $path): void
    {
        $count = count($instructions);
        $i = 0;
        while ($i < $count) {
            [$instruction, $arguments] = $instructions[$i];

            // Recurse into DokuWiki 'nest' containers (used by nested lists and Markdown/commonmark).
            if ($instruction === 'nest' && is_array($arguments[0] ?? null)) {
                $this->collectSlots($arguments[0], array_merge($path, [$i]));
                $i++;
                continue;
            }

            // Merge adjacent cdata with simple inline non-translatable tokens (monospace, acronym, entity)
            // so a sentence is never split mid-phrase (e.g. "850 MB/s" or "Check ''/path'' before running").
            if ($instruction === 'cdata' || $this->inlineAtomLengthIn($instructions, $i) > 0) {
                $start = $i;
                $combined = '';
                $inlineAtoms = [];
                $end = $i;
                while ($i < $count) {
                    $cur = $instructions[$i][0];
                    if ($cur === 'cdata' && is_string($instructions[$i][1][0] ?? null)) {
                        $combined .= $instructions[$i][1][0];
                        $end = $i;
                        $i++;
                    } elseif (($atomLen = $this->inlineAtomLengthIn($instructions, $i)) > 0) {
                        $token = '__ELOG_CODE_' . count($inlineAtoms) . '__';
                        $inlineAtoms[$token] = array_slice($instructions, $i, $atomLen);
                        $combined .= $token;
                        $end = $i + $atomLen - 1;
                        $i += $atomLen;
                    } else {
                        break;
                    }
                }
                $withoutAtoms = $inlineAtoms ? str_replace(array_keys($inlineAtoms), '', $combined) : $combined;
                if (preg_match('/\p{L}/u', $withoutAtoms)
                    && preg_match('/\A(\s*)(.*?)(\s*)\z/us', $combined, $parts)) {
                    $this->slots[] = [$start, $end, 0, $parts[1], $parts[2], $parts[3], $inlineAtoms, $path];
                }
                continue;
            }

            // Skip nested/non-simple monospace blocks untouched.
            if ($instruction === 'monospace_open') {
                $depth = 1;
                $i++;
                while ($i < $count && $depth > 0) {
                    if ($instructions[$i][0] === 'monospace_open') $depth++;
                    elseif ($instructions[$i][0] === 'monospace_close') $depth--;
                    $i++;
                }
                continue;
            }

            $argument = match ($instruction) {
                'header' => 0,
                'internallink', 'externallink', 'interwikilink', 'windowssharelink', 'emaillink', 'locallink' => 1,
                default => null,
            };
            if ($argument !== null && is_string($arguments[$argument] ?? null)) {
                if (preg_match('/\A(\s*)(.*?)(\s*)\z/us', $arguments[$argument], $parts)
                    && preg_match('/\p{L}/u', $parts[2])) {
                    $this->slots[] = [$i, $i, $argument, $parts[1], $parts[2], $parts[3], [], $path];
                }
            }
            $i++;
        }
    }

    private function inlineAtomLengthIn(array $instructions, int $index): int
    {
        if (isset($instructions[$index + 2])
            && $instructions[$index][0] === 'monospace_open'
            && $instructions[$index + 1][0] === 'cdata'
            && is_string($instructions[$index + 1][1][0] ?? null)
            && $instructions[$index + 2][0] === 'monospace_close') {
            return 3;
        }
        if (isset($instructions[$index])
            && in_array($instructions[$index][0], ['acronym', 'entity', 'smiley'], true)) {
            return 1;
        }
        return 0;
    }

    public function layout(): string
    {
        $this->prepare();
        return hash('sha256', serialize($this->slots));
    }

    public function prompt(): array
    {
        $this->prepare();
        $this->markers = [];
        return [
            'title' => $this->mask($this->title),
            'body' => array_map(fn ($slot) => $this->mask($slot[4]), $this->slots),
        ];
    }

    /**
     * Prepare a single chunk prompt (0-based chunkIndex) for progressive translation.
     * Chunk 0 includes the document title; later chunks pass the source title as read-only context.
     */
    public function slotCount(): int
    {
        $this->prepare();
        return count($this->slots);
    }

    public function chunkCount(int $chunkSize = self::CHUNK_SIZE): int
    {
        $this->prepare();
        return max(1, (int)ceil(count($this->slots) / max(1, $chunkSize)));
    }

    public function promptChunk(int $chunkIndex, int $chunkSize = self::CHUNK_SIZE): array
    {
        $this->prepare();
        $this->markers = [];
        $offset = $chunkIndex * max(1, $chunkSize);
        $slice = array_slice($this->slots, $offset, max(1, $chunkSize));
        $body = array_map(fn ($slot) => $this->mask($slot[4]), $slice);
        if ($chunkIndex === 0) {
            return ['title' => $this->mask($this->title), 'body' => $body];
        }
        return [
            'title' => $this->mask($this->title),
            'body' => $body,
        ];
    }

    public function acceptChunk(int $chunkIndex, array $input, array $output): array
    {
        if (!is_array($output['body'] ?? null) || !array_is_list($output['body'])
            || count($output['body']) !== count($input['body'])) {
            throw new RuntimeException('The provider returned an invalid translation.');
        }
        $title = $chunkIndex === 0
            ? $this->restore($input['title'], $output['title'] ?? null, true)
            : null;
        $body = array_map(fn ($source, $target) => $this->restore($source, $target), $input['body'], $output['body']);
        return ['title' => $title, 'body' => $body];
    }

    /** Render HTML with already-translated body slots replaced and untranslated slots left in source text. */
    public function renderPartial(array $translatedBodyByOffset): string
    {
        $this->prepare();
        $fullBody = [];
        foreach ($this->slots as $offset => $slot) {
            $fullBody[$offset] = $translatedBodyByOffset[$offset] ?? $slot[4];
        }
        return $this->render(['title' => $this->title, 'body' => $fullBody]);
    }

    private function mask(string $text): string
    {
        // Preserve inline code sentinels, literal markers, commands, technical references and quantities.
        $pattern = <<<'REGEX'
~__ELOG_CODE_[0-9]+__|__ELOG_[0-9]+__|^[ \t]*(?:[$#]\h+|(?:sudo|ssh|curl|wget|docker|kubectl|git|python[23]?|export)\h+)[^\r\n]+
|\x60[^\x60\r\n]+\x60
|(?:[a-z][a-z0-9+.-]*://|mailto:)[^\s<>"']+
|(?<![\p{L}\d_])(?:\.{1,2}/|/)?[\p{L}\d_.+-]+(?:/[\p{L}\d_.+-]*[\p{L}\d_+-])+
|(?<![\p{L}\d_])[\p{L}][\p{L}\d_+-]*(?::[\p{L}\d_+-]+)+
|(?<![\p{L}\d_])[\p{L}\d_.+-]+\.(?:root|png|jpe?g|gif|webp|pdf|csv|log|txt|json|ya?ml|sh)\b
|(?<![\p{L}\d_])[+\-−]?\d+(?:[.,:]\d+)*(?:[eE][+\-−]?\d+)?
    \h*(?:[%‰°℃℉](?:[CF])?|(?:[fpnumµμkMGT]?(?:Hz|Pa|eV|V|A|W|J|s|m|g|K|T|Ω|rad|B)|rpm|ADC|DAC)
    (?![\p{L}\d_]))
~imux
REGEX;
        return preg_replace_callback($pattern, function ($match) {
            $key = '__ELOG_' . count($this->markers) . '__';
            $this->markers[$key] = $match[0];
            return $key;
        }, $text);
    }

    public function accept(array $input, array $output): array
    {
        if (!is_string($output['title'] ?? null) || !is_array($output['body'] ?? null)
            || !array_is_list($output['body']) || count($output['body']) !== count($input['body'])) {
            throw new RuntimeException('The provider returned an invalid translation.');
        }
        return [
            'title' => $this->restore($input['title'], $output['title'], true),
            'body' => array_map(fn ($source, $target) => $this->restore($source, $target), $input['body'], $output['body']),
        ];
    }

    private function restore(string $source, mixed $text, bool $isTitle = false): string
    {
        if (!preg_match('/\p{L}/u', preg_replace('/__ELOG_[0-9]+__/', '', $source))) {
            return strtr($source, $this->markers);
        }
        if (!is_string($text) || trim($text) === '' || ($isTitle && preg_match('/[\r\n]/', $text))) {
            throw new RuntimeException('The provider returned an invalid translation.');
        }
        preg_match_all('/__ELOG_[0-9]+__/', $source, $expected);
        preg_match_all('/__ELOG_[0-9]+__/', $text, $actual);
        $expectedTokens = $expected[0];
        $actualTokens = $actual[0];
        sort($expectedTokens);
        sort($actualTokens);
        if ($actualTokens !== $expectedTokens) {
            throw new RuntimeException('The provider changed protected source text.');
        }
        return strtr(trim($text), $this->markers);
    }

    public function render(array $translated): string
    {
        $this->prepare();
        $headers = [];
        $used = [];
        $headingByPath = [];
        $slotByPath = [];
        foreach ($this->slots as $offset => $slot) {
            [$start, $end, $argument, $before, $source, $after, $inlineCodes, $path] = $slot;
            $pathKey = implode('.', $path);
            $target = $translated['body'][$offset];
            $container = $this->instructionsAtPath($path);
            if (($container[$start][0] ?? '') === 'header') {
                $headingByPath[$pathKey][$start] = $target;
                continue;
            }
            $slotByPath[$pathKey][$start] = [$end, $argument, $before . $target . $after, $inlineCodes];
        }

        $renderedInstructions = $this->applySlots($this->instructions, [], $slotByPath, $headingByPath, $headers, $used);

        $html = $this->inPage(static function () use ($renderedInstructions) {
            return p_render('xhtml', $renderedInstructions, $info) ?? '';
        });
        // Keep existing heading IDs so same-page and inbound links still resolve.
        return preg_replace_callback('~(<h[1-6]\b[^>]*\bid="([^"]+)"[^>]*>).*?(</h[1-6]>)~s', static function ($match) use ($headers) {
            return isset($headers[$match[2]]) ? $match[1] . hsc($headers[$match[2]]) . $match[3] : $match[0];
        }, $html);
    }

    private function instructionsAtPath(array $path): array
    {
        $cur = $this->instructions;
        foreach ($path as $idx) {
            $cur = $cur[$idx][1][0] ?? [];
        }
        return $cur;
    }

    private function applySlots(
        array $instructions, array $path, array $slotByPath, array $headingByPath, array &$headers, array &$used
    ): array {
        $pathKey = implode('.', $path);
        $slots = $slotByPath[$pathKey] ?? [];
        $headings = $headingByPath[$pathKey] ?? [];
        $rendered = [];
        $count = count($instructions);
        for ($i = 0; $i < $count; $i++) {
            $inst = $instructions[$i];
            if ($inst[0] === 'nest' && is_array($inst[1][0] ?? null)) {
                $inst[1][0] = $this->applySlots($inst[1][0], array_merge($path, [$i]), $slotByPath, $headingByPath, $headers, $used);
                $rendered[] = $inst;
                continue;
            }
            if ($inst[0] === 'header' && trim((string)($inst[1][0] ?? '')) !== '') {
                $anchor = sectionID($inst[1][0], $used);
                if (isset($headings[$i])) $headers[$anchor] = $headings[$i];
            }
            if (!isset($slots[$i])) {
                $rendered[] = $inst;
                continue;
            }
            [$end, $argument, $fullText, $inlineCodes] = $slots[$i];
            if (!$inlineCodes) {
                // Only renderer text parameters are replaced. Model output is never parsed as wiki syntax.
                $inst[1][$argument] = $fullText;
                $rendered[] = $inst;
                $i = $end;
                continue;
            }
            $pos = $inst[2] ?? 0;
            $parts = preg_split('/(__ELOG_CODE_[0-9]+__)/', $fullText, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as $part) {
                if ($part === '') continue;
                if (isset($inlineCodes[$part])) {
                    foreach ($inlineCodes[$part] as $atomInst) {
                        $rendered[] = $atomInst;
                    }
                } else {
                    $rendered[] = ['cdata', [$part], $pos];
                }
            }
            $i = $end;
        }
        return $rendered;
    }

    private function inPage(callable $render): mixed
    {
        global $ID;
        $previous = $ID;
        $ID = $this->id;
        try {
            return $render();
        } finally {
            $ID = $previous;
        }
    }
}
