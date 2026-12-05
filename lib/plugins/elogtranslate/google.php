<?php

/** Cloud Translation Basic NMT meters input code points per target language. */
final class ElogTranslationGoogle
{
    public static function request(string $language, array $source): array
    {
        $query = [];
        $layout = [];
        foreach (array_merge([$source['title']], $source['body']) as $slot) {
            // Keep protected text out of the provider request and restore it between translated phrases.
            $pieces = preg_split('/(__ELOG_[0-9]+__)/', $slot, -1, PREG_SPLIT_DELIM_CAPTURE);
            $layout[] = array_map(static function ($piece) use (&$query) {
                if (preg_match('/\A__ELOG_[0-9]+__\z/', $piece) || !preg_match('/\p{L}/u', $piece)) return $piece;
                preg_match('/\A(\s*)(.*?)(\s*)\z/us', $piece, $parts);
                $index = count($query);
                $query[] = $parts[2];
                return [$index, $parts[1], $parts[3]];
            }, $pieces);
        }
        if (!$query || count($query) > 128) {
            throw new ElogTranslationProblem('Cloud Translation requires between 1 and 128 text fragments. Choose another service for this entry.');
        }
        $body = json_encode(['q' => $query, 'target' => $language, 'format' => 'text', 'model' => 'nmt'],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $characters = array_sum(array_map(static fn ($phrase) => mb_strlen($phrase, 'UTF-8'), $query));
        return [$body, $layout, count($query), $characters];
    }

    public static function translate(array $profile, array $request): array
    {
        [$body, $layout, $count, $characters] = $request;
        $headers = $profile['api_key'] === '' ? [] : ['X-Goog-Api-Key: ' . $profile['api_key']];
        [$state, $response, $message] = ElogTranslationHttp::post($profile['url'], $body, $headers);
        if ($state !== 'success') return [$state, [], null, $message];

        $usage = ['billed_characters' => $characters];
        $phrases = $response['data']['translations'] ?? null;
        $translated = [];
        if (is_array($phrases) && array_is_list($phrases) && count($phrases) === $count) {
            foreach ($phrases as $phrase) {
                $text = $phrase['translatedText'] ?? null;
                if (!is_string($text) || trim($text) === '') break;
                $translated[] = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        if (count($translated) !== $count) {
            return ['failed', $usage, null, 'The provider returned an invalid translation.'];
        }
        $slots = array_map(static function ($pieces) use ($translated) {
            return implode('', array_map(static fn ($piece) => is_array($piece)
                ? $piece[1] . $translated[$piece[0]] . $piece[2]
                : $piece, $pieces));
        }, $layout);
        return ['success', $usage, ['title' => array_shift($slots), 'body' => $slots], ''];
    }
}
