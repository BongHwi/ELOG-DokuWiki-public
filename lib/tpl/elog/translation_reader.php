<?php

/** Match supported browser preferences by quality, preserving the order of ties. */
function elog_translation_browser_language(string $header): ?string
{
    $preferred = null;
    $best = 0.0;
    foreach (explode(',', $header) as $part) {
        if (!preg_match('/\A\s*(ko|en|ja)(?:-[a-z0-9]{1,8})*\s*(?:;\s*q=(0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?))?\s*\z/i', $part, $match)) continue;
        $quality = (float)($match[2] ?? '1');
        if ($quality <= $best) continue;
        $preferred = strtolower($match[1]);
        $best = $quality;
        if ($quality === 1.0) break;
    }
    return $preferred;
}

function elog_translation_reader_copy(string $locale): array
{
    return match ($locale) {
        'ko' => [
            'label' => '번역됨', 'language' => '번역 언어', 'original' => '원문 (번역 끄기)', 'original_short' => '원문', 'apply' => '적용',
            'banner' => '한국어로 번역된 글입니다.', 'view_original' => '원문 보기',
            'retranslate' => '다시 번역', 'retranslate_submit' => '새로 번역해 덮어쓰기', 'service' => '모델',
            'auto_translating' => '한국어로 자동 번역 중입니다...', 'keep_original' => '원문 유지',
            'auto_failed' => '자동 번역에 실패했습니다. 원문을 표시합니다.',
            'translate' => '한국어로 번역하기', 'refresh' => '번역 갱신하기', 'translating' => '번역 중...',
            'stale' => '원문이 수정되어 번역 갱신이 필요합니다. 현재 원문을 표시합니다.',
            'missing' => '아직 이 언어의 번역본이 없습니다. 원문을 표시합니다.',
            'unavailable' => '번역본을 불러오지 못했습니다. 원문을 표시합니다.',
        ],
        'ja' => [
            'label' => '翻訳済み', 'language' => '翻訳言語', 'original' => '原文 (翻訳オフ)', 'original_short' => '原文', 'apply' => '適用',
            'banner' => '日本語に翻訳された記事です。', 'view_original' => '原文を見る',
            'retranslate' => '再翻訳', 'retranslate_submit' => '上書きで再翻訳', 'service' => 'モデル',
            'auto_translating' => '日本語に自動翻訳しています...', 'keep_original' => '原文のまま',
            'auto_failed' => '自動翻訳に失敗しました。原文を表示します。',
            'translate' => '日本語に翻訳する', 'refresh' => '翻訳を更新する', 'translating' => '翻訳中...',
            'stale' => '原文が更新されたため翻訳の更新が必要です。現在の原文を表示します。',
            'missing' => 'この言語の翻訳はまだありません。原文を表示します。',
            'unavailable' => '翻訳を読み込めませんでした。原文を表示します。',
        ],
        default => [
            'label' => 'Translated', 'language' => 'Translation language', 'original' => 'Original (Off)', 'original_short' => 'Original', 'apply' => 'Apply',
            'banner' => 'Translated into English.', 'view_original' => 'View original',
            'retranslate' => 'Retranslate', 'retranslate_submit' => 'Regenerate & overwrite', 'service' => 'Model',
            'auto_translating' => 'Auto-translating into English...', 'keep_original' => 'Keep original',
            'auto_failed' => 'Auto-translation failed. Showing the original.',
            'translate' => 'Translate', 'refresh' => 'Update translation', 'translating' => 'Translating...',
            'stale' => 'This translation is out of date. Showing the original.',
            'missing' => 'No current translation is available. Showing the original.',
            'unavailable' => 'The translation could not be loaded. Showing the original.',
        ],
    };
}
