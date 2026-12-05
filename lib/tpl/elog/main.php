<?php
/** DokuWiki ELOG workspace template. */
if (!defined('DOKU_INC')) die();

global $ACT;
// Keep the display language in a small, server-validated cookie so that it
// follows readers between entries without asking a translation service.
$elogTranslationLanguages = ['original', 'ko', 'en', 'ja'];
$elogRequestedLanguage = isset($_GET['elog_lang']) && is_string($_GET['elog_lang'])
    ? $_GET['elog_lang']
    : '';
if (in_array($elogRequestedLanguage, $elogTranslationLanguages, true)) {
    setcookie('elog_lang', $elogRequestedLanguage, [
        'expires' => time() + 31536000,
        'path' => DOKU_BASE,
        'secure' => is_ssl(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
$elogStoredLanguage = $_COOKIE['elog_lang'] ?? null;
$elogChosenLanguage = in_array($elogRequestedLanguage, $elogTranslationLanguages, true)
    ? $elogRequestedLanguage
    : (in_array($elogStoredLanguage, $elogTranslationLanguages, true) ? $elogStoredLanguage : null);
$GLOBALS['elogChosenLanguage'] = $elogChosenLanguage;
$elogSelectedLanguage = $elogChosenLanguage ?? 'original';
require_once __DIR__ . '/elog_functions.php';
require_once __DIR__ . '/workspace_directory.php';
require_once __DIR__ . '/translation_reader.php';
$elogBrowserLanguage = elog_translation_browser_language($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
$elogMastLanguage = $elogChosenLanguage ?? ($elogBrowserLanguage ?? 'original');
$elogMastLocale = $elogMastLanguage !== 'original'
    ? $elogMastLanguage
    : ($elogBrowserLanguage ?? (elog_translation_browser_language($conf['lang'] ?? '') ?? 'en'));
$elogMastCopy = elog_translation_reader_copy($elogMastLocale);
$elogMastLangLabels = ['original' => $elogMastCopy['original'], 'ko' => '한국어', 'en' => 'English', 'ja' => '日本語'];
$elogMastLangShort = ['original' => $elogMastCopy['original_short'] ?? $elogMastCopy['original'], 'ko' => '한국어', 'en' => 'English', 'ja' => '日本語'];
$elogTranslationEnabled = !plugin_isdisabled('elogtranslate');
elog_handle_actions();
elog_handle_logbook_admin();
elog_handle_delete_page();

$isHomePage = ($ID == $conf['start'] && $ACT === 'show' && empty($REV) && empty($DATE_AT));
$isHelpNs = ($ID === 'help' || strncmp($ID, 'help:', 5) === 0);
$isProfile = ($ACT === 'profile');
$isLogEntry = elog_is_log_entry($ID);
$isBook = !$isHelpNs && elog_is_logbook_root();
$readable = auth_quickaclcheck($ID) >= AUTH_READ;
$isEntryView = $isLogEntry && !empty($INFO['exists']) && $ACT === 'show' && empty($REV) && empty($DATE_AT) && $readable;
// DokuWiki can normalize a gallery action to 'show' before rendering the template.
$requestedAction = $_REQUEST['do'] ?? '';
$galleryAction = in_array($requestedAction, ['photos', 'rootplots'], true) ? $requestedAction : $ACT;
$isPhotos = $galleryAction === 'photos';
$isRootPlots = $galleryAction === 'rootplots';
$isBookView = $isBook && ($ACT === 'show' || $isPhotos || $isRootPlots) && empty($REV) && empty($DATE_AT) && $readable;
$isPrint = isset($_GET['elog_print']) && $_GET['elog_print'] === '1' && ($isEntryView || $isBookView);
$canManageBook = $isBookView && elog_can_manage_book_start($ID);
$canExportPdf = $ACT === 'show' && !empty($INFO['exists']) && $readable && !plugin_isdisabled('dw2pdf');
$hasBookMenu = $isBookView && ($canManageBook || $canExportPdf);
if (!$isPrint) elog_workspace_handle_tags();
$fixedWidth = isset($_COOKIE['elog_fixed_width']) && $_COOKIE['elog_fixed_width'] === '1';
$elogThemes = [
    'precision' => 'Precision Lab',
    'control-room' => 'Control Room',
    'workbench' => 'Split Workbench',
    'chronicle' => 'Chronicle',
];
$activeTheme = (isset($_COOKIE['elog_theme']) && isset($elogThemes[$_COOKIE['elog_theme']]))
    ? $_COOKIE['elog_theme']
    : 'precision';
$bookId = ($isBook || $isLogEntry) ? getNS($ID) . ':' . $conf['start'] : '';
$bookReadable = $bookId !== '' && auth_quickaclcheck($bookId) >= AUTH_READ && (!$isLogEntry || ($readable && !empty($INFO['exists'])));
$bookPages = $bookReadable ? elog_get_pages(getNS($bookId)) : [];
$bookTitle = $bookReadable ? strtoupper(getNS($bookId)) : '';
if ($bookReadable && page_exists($bookId)) $bookTitle = p_get_metadata($bookId, 'title') ?: $bookTitle;
$bookDates = array_filter(array_column($bookPages, 'date'));
$photoCount = 0;
$plotCount = array_sum(array_column($bookPages, 'plot_count'));
if ($bookReadable) {
    $readableNumbers = array_fill_keys(array_column($bookPages, 'id'), true);
    foreach (elog_attachment_files(getNS($bookId)) as $number => $files) {
        if (!isset($readableNumbers[$number])) continue;
        foreach ($files as $file) if (elog_is_image_attachment($file['name'])) $photoCount++;
    }
}
$entrySubject = '';
$entrySourceSubject = '';
$entryTranslation = null;
$entryTranslationNotice = '';
$entryTranslationStatus = '';
$entryTranslationHelper = null;
$entryAutoTranslateLang = null;
$canManageTranslation = false;
$canRequestTranslation = false;
$entryTranslationHash = '';
$entryAdminProfiles = [];
if ($isEntryView) {
    $entryData = elog_get_entry_data($ID);
    $entrySourceSubject = $entryData['subject'] ?: (p_get_metadata($ID, 'title') ?: noNS($ID));
    $entrySubject = $entrySourceSubject;
    if (!plugin_isdisabled('elogtranslate')) {
        $entryTranslationHelper = plugin_load('helper', 'elogtranslate');
        if ($entryTranslationHelper) {
            header('Vary: Accept-Language', false);
            $canManageTranslation = $entryTranslationHelper->canManage($ID);
            $canRequestTranslation = $entryTranslationHelper->canRequestTranslation($ID);
            if ($canManageTranslation && !$isPrint) {
                $entryAdminProfiles = $entryTranslationHelper->profiles($ID);
                if ($entryAdminProfiles) $entryTranslationHash = $entryTranslationHelper->sourceHash($ID) ?? '';
            }
            $browserLanguage = elog_translation_browser_language($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
            $effectiveLanguage = $elogChosenLanguage ?? ($browserLanguage ?? 'original');
            $elogSelectedLanguage = $effectiveLanguage;
            $entryTranslationLocale = $effectiveLanguage !== 'original'
                ? $effectiveLanguage
                : ($browserLanguage ?? (elog_translation_browser_language($conf['lang']) ?? 'en'));
            $entryTranslationCopy = elog_translation_reader_copy($entryTranslationLocale);

            if ($effectiveLanguage !== 'original') {
                $translationResult = $entryTranslationHelper->read($ID, $effectiveLanguage);
                $status = $translationResult['status'] ?? 'unavailable';
                $entryTranslationStatus = $status;
                if ($status === 'ready') {
                    $entryTranslation = $translationResult;
                    $entrySubject = $entryTranslation['title'];
                } else {
                    $sourceLang = $entryTranslationHelper->detectSourceLanguage($ID);
                    if ($elogChosenLanguage !== null || ($sourceLang !== null && $sourceLang !== $effectiveLanguage)) {
                        $entryTranslationNotice = $entryTranslationCopy[$status] ?? $entryTranslationCopy['unavailable'];
                    }
                    if (!$isPrint && $canRequestTranslation && in_array($status, ['missing', 'stale'], true)) {
                        $entryTranslationHash = $entryTranslationHelper->sourceHash($ID) ?? '';
                        if ($entryTranslationHash !== '' && $entryTranslationHelper->shouldAutoTranslate($ID, $effectiveLanguage)) {
                            $entryAutoTranslateLang = $effectiveLanguage;
                        }
                    }
                }
            }
        }
    }
}
$entryFontSize = trim((string) tpl_getConf('fontsize_entry'));
if (!preg_match('/^(?:[0-9]+(?:\.[0-9]+)?)(?:px|em|rem|%|pt)$/i', $entryFontSize)) $entryFontSize = '15px';
$printQuery = $_GET;
unset($printQuery['id'], $printQuery['do'], $printQuery['rev'], $printQuery['date']);
$printQuery['elog_print'] = '1';

// Serialize the displayed page with the delete digest.
$delete_view_lock = false;
$delete_view_digest = '';
if (!$isPrint && !empty($INFO['isadmin']) && $ACT === 'show' && empty($REV) && empty($DATE_AT) && !empty($INFO['exists'])) {
    $delete_view_lock = @fopen($conf['lockdir'] . '/elog-edit-' . hash('sha256', $ID) . '.lock', 'c');
    if ($delete_view_lock !== false && flock($delete_view_lock, LOCK_SH)) {
        clearstatcache();
        if (page_exists($ID)) $delete_view_digest = hash('sha256', rawWiki($ID));
    } else {
        if ($delete_view_lock !== false) fclose($delete_view_lock);
        $delete_view_lock = false;
    }
}
?><!DOCTYPE html>
<html<?php echo !$isPrint ? ' data-theme="' . hsc($activeTheme) . '"' : '' ?> lang="<?php echo hsc($conf['lang']) ?>" dir="<?php echo hsc($lang['direction']) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php tpl_pagetitle() ?> [<?php echo hsc($conf['title']) ?>]</title>
    <link href="<?php echo hsc(elog_frontend_asset_url('bootstrap-5.3.3/css/bootstrap.min.css', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css')); ?>" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <?php tpl_metaheaders(); echo tpl_favicon(array('favicon', 'mobile')); tpl_includeFile('meta.html'); ?>
    <?php
    $stylesheets = ['css/workspace.css', 'css/directory.css', 'css/entries.css'];
    if (($isBookView || $isEntryView) && !$isPrint) $stylesheets[] = 'book-base.css';
    if ($isEntryView && !$isPrint) $stylesheets[] = 'entry-base.css';
    if (!$isPrint) $stylesheets[] = 'workspace-theme.css';
    if ($isBookView && !$isPrint) $stylesheets[] = 'css/book-list.css';
    if ($isEntryView && !$isPrint) $stylesheets[] = 'css/detail.css';
    if ($isProfile) $stylesheets[] = 'css/profile.css';
    $stylesheets[] = 'css/book-shell.css';
    $isSourceEditor = in_array($ACT, ['book_info_form', 'newlog_form', 'edit_form', 'reply_form'], true);
    if ($isSourceEditor) $stylesheets[] = 'css/editor.css';
    if (!$isPrint) $stylesheets[] = 'css/themes.css';
    foreach ($stylesheets as $stylesheet):
        $styleUrl = tpl_basedir() . $stylesheet . '?v=' . (string) @filemtime(__DIR__ . '/' . $stylesheet);
    ?>
    <link rel="stylesheet" href="<?php echo hsc($styleUrl) ?>">
    <?php endforeach; ?>
    <?php if ($isSourceEditor): ?><script defer src="<?php echo hsc(tpl_basedir() . 'editor.js?v=' . @filemtime(__DIR__ . '/editor.js')) ?>"></script><?php endif; ?>
    <style>.elog-workspace .page-content-entry { --entry-font-size: <?php echo hsc($entryFontSize) ?>; font-size: <?php echo hsc($entryFontSize) ?>; }</style>
</head>
<body class="elog-workspace<?php echo $isPrint ? ' elog-print-preview' : '' ?>">
<?php if (!$isPrint): ?>
<?php tpl_includeFile('header.html'); html_msgarea(); ?>
<header class="workspace-mast mast">
    <div class="workspace-wrap workspace-mast-row mast-row">
        <a class="workspace-brand brand" href="<?php echo wl() ?>">E-Log</a>
        <nav class="workspace-books mast-links" aria-label="Logbooks">
            <a class="workspace-all-books" href="<?php echo wl() ?>"<?php echo $isHomePage ? ' aria-current="page"' : '' ?>>All logbooks</a>
            <span class="workspace-books-separator" aria-hidden="true">›</span>
            <?php foreach (elog_get_logbooks() as $lb): $lbId = $lb . ':' . $conf['start']; if (auth_quickaclcheck($lbId) < AUTH_READ) continue; ?>
                <a href="<?php echo wl($lbId) ?>"<?php echo $bookId === $lbId ? ' aria-current="page"' : '' ?>><?php echo hsc(strtoupper($lb)) ?></a>
            <?php endforeach; ?>
        </nav>
        <nav class="workspace-site-nav" aria-label="Site navigation">
            <a href="<?php echo wl('help:start') ?>"<?php echo $isHelpNs ? ' aria-current="page"' : '' ?>>Help</a>
            <?php if ($elogTranslationEnabled): ?>
            <details class="workspace-menu workspace-lang-menu" data-lang-menu>
                <summary aria-label="<?php echo hsc($elogMastCopy['language']) ?>" title="<?php echo hsc($elogMastCopy['language']) ?>">
                    <svg class="lang-globe" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
                    <span data-lang-label><?php echo hsc($elogMastLangShort[$elogMastLanguage] ?? $elogMastCopy['original_short']) ?></span>
                    <span class="theme-caret" aria-hidden="true">▾</span>
                </summary>
                <div class="workspace-menu-panel" role="menu" aria-label="<?php echo hsc($elogMastCopy['language']) ?>">
                    <span class="workspace-menu-heading"><?php echo hsc($elogMastCopy['language']) ?></span>
                    <?php foreach ($elogMastLangLabels as $langKey => $langLabel): ?>
                    <button type="button" role="menuitemradio" class="theme-option" data-lang-option="<?php echo hsc($langKey) ?>" data-lang-short="<?php echo hsc($elogMastLangShort[$langKey] ?? $langLabel) ?>" aria-checked="<?php echo $elogMastLanguage === $langKey ? 'true' : 'false' ?>">
                        <span class="theme-option-name"><?php echo hsc($langLabel) ?></span>
                        <span class="theme-option-check" aria-hidden="true">✓</span>
                    </button>
                    <?php endforeach; ?>
                </div>
            </details>
            <?php endif; ?>
            <?php if (empty($INFO['userinfo'])): ?>
            <details class="workspace-menu workspace-theme-menu" data-theme-menu>
                <summary aria-label="Theme">
                    <span class="theme-swatch theme-swatch-<?php echo hsc($activeTheme) ?>" data-theme-current-swatch aria-hidden="true"></span>
                    <span data-theme-label><?php echo hsc($elogThemes[$activeTheme]) ?></span>
                    <span class="theme-caret" aria-hidden="true">▾</span>
                </summary>
                <div class="workspace-menu-panel" role="menu" aria-label="Select theme">
                    <?php foreach ($elogThemes as $themeKey => $themeName): ?>
                    <button type="button" role="menuitemradio" class="theme-option" data-theme-option="<?php echo hsc($themeKey) ?>" aria-checked="<?php echo $activeTheme === $themeKey ? 'true' : 'false' ?>">
                        <span class="theme-swatch theme-swatch-<?php echo hsc($themeKey) ?>" aria-hidden="true"></span>
                        <span class="theme-option-name"><?php echo hsc($themeName) ?></span>
                        <span class="theme-option-check" aria-hidden="true">✓</span>
                    </button>
                    <?php endforeach; ?>
                </div>
            </details>
            <?php endif; ?>
        </nav>
        <div class="workspace-account">
            <?php if (empty($INFO['userinfo'])): ?><a href="<?php echo wl($ID, 'do=login') ?>">Login</a><?php else: ?>
            <details class="workspace-menu workspace-user-menu" data-theme-menu><summary aria-label="User menu"><?php echo hsc($INFO['userinfo']['name']) ?></summary><div class="workspace-menu-panel">
                <a href="<?php echo wl($ID, 'do=profile') ?>">Profile</a>
                <?php if (!empty($INFO['isadmin'])): ?><a href="<?php echo wl($ID, 'do=index') ?>">Index</a><a href="<?php echo wl($ID, 'do=admin') ?>">Configure</a><?php endif; ?>
                <div class="workspace-menu-section" role="group" aria-label="Select theme">
                    <span class="workspace-menu-heading">Theme</span>
                    <?php foreach ($elogThemes as $themeKey => $themeName): ?>
                    <button type="button" role="menuitemradio" class="theme-option" data-theme-option="<?php echo hsc($themeKey) ?>" aria-checked="<?php echo $activeTheme === $themeKey ? 'true' : 'false' ?>">
                        <span class="theme-swatch theme-swatch-<?php echo hsc($themeKey) ?>" aria-hidden="true"></span>
                        <span class="theme-option-name"><?php echo hsc($themeName) ?></span>
                        <span class="theme-option-check" aria-hidden="true">✓</span>
                    </button>
                    <?php endforeach; ?>
                </div>
                <a href="<?php echo wl($ID, 'do=logout&sectok='.getSecurityToken()) ?>">Logout</a>
            </div></details><?php endif; ?>
        </div>
    </div>
</header>
<?php if (!$isHomePage && !$isProfile && ($bookReadable || !empty($INFO['isadmin']) || ($ACT === 'show' && !empty($INFO['exists']) && $readable && ($isLogEntry || $isBook)))): ?>
<div class="workspace-actions action-row"><div class="workspace-wrap workspace-action-row action-links">
    <?php if ($bookReadable): ?>
    <nav class="workspace-book-actions" aria-label="Logbook actions">
        <a href="<?php echo wl($bookId, elog_list_state()) ?>#elog-find">Find</a>
        <span class="workspace-section-links section-links" role="group" aria-label="Logbook sections"><a class="workspace-section-link" href="<?php echo wl($bookId, elog_list_state()) ?>"<?php echo $isEntryView ? ' aria-current="location"' : ($isBookView && !$isPhotos && !$isRootPlots ? ' aria-current="page"' : '') ?>>Entries <span><?php echo count($bookPages) ?></span></a>
        <a class="workspace-section-link" href="<?php echo wl($bookId, 'do=photos') ?>"<?php echo $isPhotos ? ' aria-current="page"' : '' ?>>Photos <span><?php echo $photoCount ?></span></a>
        <a class="workspace-section-link" href="<?php echo wl($bookId, 'do=rootplots') ?>"<?php echo $isRootPlots ? ' aria-current="page"' : '' ?>>ROOT plots <span><?php echo $plotCount ?></span></a></span>
    </nav>
    <?php endif; ?>
    <?php if (!$isEntryView): ?><nav class="workspace-page-actions" aria-label="Page actions">
        <?php if ($isBookView) elog_render_print_link($ID, $printQuery); ?>
        <?php if ($hasBookMenu): ?><details class="workspace-menu workspace-book-menu"><summary aria-label="More logbook actions">⋯</summary><div class="workspace-menu-panel"><?php endif; ?>
        <?php if ($canExportPdf): ?>
            <?php if ($isLogEntry): ?><a href="<?php echo wl($ID, ['do' => 'export_pdf', 'rev' => $REV]) ?>">Entry PDF</a><?php elseif ($isBook): ?><a href="<?php echo wl($ID, ['do' => 'export_pdfns', 'book_ns' => getNS($ID), 'book_title' => getNS($ID), 'book_skipforbiddenpages' => 1]) ?>">Logbook PDF</a><?php endif; ?>
        <?php endif; ?>
        <?php if ($canManageBook): ?><a href="<?php echo wl($ID, 'do=elog_book_info_edit') ?>"><?php echo page_exists($ID) ? 'Edit' : 'Create' ?> book information</a><?php endif; ?>
        <?php if ($isBookView) elog_render_page_delete_action($ID, $delete_view_digest, ' book information');
              else elog_render_page_edit_actions($ID, $delete_view_digest); ?>
        <?php if ($hasBookMenu): ?></div></details><?php endif; ?>
    </nav><?php endif; ?>
    <label class="workspace-width"><input type="checkbox" <?php echo $fixedWidth ? 'checked' : '' ?> onchange="document.cookie='elog_fixed_width='+(this.checked?'1':'0')+';path=/;max-age=31536000';location.reload();"> Desktop width</label>
    <?php if ($bookReadable && elog_can_post(getNS($bookId))): ?><a class="workspace-primary action-primary" href="<?php echo wl($bookId, 'do=newlog') ?>">New Log</a><?php endif; ?>
</div></div>
<?php endif; ?>
<?php endif; ?>
<div class="workspace-viewport"><div class="workspace-layout<?php echo $fixedWidth && !$isPrint && !$isHomePage ? ' desktop-width' : '' ?>"><main class="workspace-wrap workspace-main<?php echo $fixedWidth && !$isPrint && !$isHomePage ? ' desktop-width' : '' ?>" id="main">
    <?php if ($isPrint): ?><div class="workspace-print-bar"><span>Print preview</span><button type="button" onclick="window.print()">Print</button></div><?php if ($isEntryView): ?><h1<?php if ($entryTranslation !== null) echo ' lang="' . hsc($elogSelectedLanguage) . '"' ?>><?php echo hsc($entrySubject) ?></h1><?php endif; ?><?php endif; ?>
    <?php tpl_flush(); if (!$isPrint) tpl_includeFile('pageheader.html'); ?>
    <div class="page-content<?php echo $isHomePage ? ' page-content-home' : ($isLogEntry ? ' page-content-entry' : '') ?>">
    <?php
    if ($isPrint && $isBookView) {
        echo '<h1>' . hsc($bookTitle) . '</h1>';
        elog_render_list(true, $bookPages);
    } elseif ($isProfile) {
        echo '<section class="workspace-profile">';
        tpl_content(false);
        echo '</section>';
    } elseif ($ACT == 'book_info_form') {
        $bookInfo = isset($_POST['book_info']) && is_string($_POST['book_info']) ? $_POST['book_info'] : (page_exists($ID) ? rawWiki($ID) : '');
        $bookInfoDigest = isset($_POST['source_digest']) && is_string($_POST['source_digest']) ? $_POST['source_digest'] : hash('sha256', $bookInfo);
        echo '<h1>' . (page_exists($ID) ? 'Edit' : 'Create') . ' book information</h1><form class="workspace-book-info-form" method="post" action="' . wl($ID) . '">';
        echo '<input type="hidden" name="do" value="elog_book_info_save"><input type="hidden" name="sectok" value="' . hsc(getSecurityToken()) . '"><input type="hidden" name="source_digest" value="' . hsc($bookInfoDigest) . '">';
        elog_render_source_editor('wiki__text', 'book_info', 'Logbook information', $bookInfo, 'book');
        echo '<button type="submit">Save</button> <a href="' . hsc(wl($ID)) . '">Cancel</a></form>';
    } elseif ($ACT == 'newlog_form') {
        $ns = getNS($ID); $meta = elog_get_existing_metadata($ns);
        elog_render_log_form($ns, $meta['categories'], $meta['tags'], 'new');
    } elseif ($ACT == 'edit_form') {
        $ns = getNS($ID); $meta = elog_get_existing_metadata($ns);
        elog_render_log_form($ns, $meta['categories'], $meta['tags'], 'edit', elog_get_entry_data($ID));
    } elseif ($ACT == 'attach_form') {
        elog_render_attach_form($ID);
    } elseif ($ACT == 'reply_form') {
        $ns = getNS($ID); $meta = elog_get_existing_metadata($ns); $parent_data = elog_get_entry_data($ID);
        $reply_data = ['type' => $parent_data['type'], 'category' => $parent_data['category'], 'tags' => '', 'subject' => 'Re: ' . preg_replace('/^Re:\s*/i', '', $parent_data['subject']), 'reply_to' => noNS($ID), 'content' => ''];
        elog_render_log_form($ns, $meta['categories'], $meta['tags'], 'new', $reply_data);
    } elseif (($isPhotos || $isRootPlots) && !$isBookView) {
        echo '<div class="alert alert-warning">You do not have permission to view this logbook.</div>';
    } elseif ($isRootPlots) {
        echo '<h1>ROOT Plots</h1>'; elog_render_root_gallery(getNS($ID));
    } elseif ($isHomePage && $readable) {
        elog_workspace_render_home($delete_view_digest);
    } elseif ($ID === 'help:start' && $ACT === 'show' && empty($REV) && empty($DATE_AT) && $readable) {
        elog_workspace_render_help_index();
    } elseif ($isBookView) {
        echo '<div class="workspace-book-heading page-heading"><h1>' . hsc($bookTitle) . '</h1>';
        if ($bookDates) {
            $first = min($bookDates);
            $last = max($bookDates);
            $range = date('j M Y', $last);
            if (date('Y-m-d', $first) !== date('Y-m-d', $last)) {
                $range = date(date('Y-m', $first) === date('Y-m', $last) ? 'j' : 'j M Y', $first) . ' – ' . $range;
            }
            echo '<p class="range">' . hsc($range . ' · ' . date('T', $last)) . '</p>';
        }
        echo '</div>';
        if (page_exists($ID)) {
            $GLOBALS['elog_rendering_book_info'] = true;
            try { ob_start(); tpl_content(false); $bookContent = ob_get_clean(); }
            finally { unset($GLOBALS['elog_rendering_book_info']); }
            $bookContent = preg_replace_callback('~<h1\b[^>]*>.*?</h1>~is', function ($match) use ($bookTitle) {
                $heading = trim(html_entity_decode(strip_tags($match[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                return $heading === trim($bookTitle) ? '' : $match[0];
            }, $bookContent, 1);
            if (trim(strip_tags($bookContent)) !== '' || preg_match('~<(?:img|iframe|video|audio|object|embed)\b~i', $bookContent)) {
                echo '<div class="workspace-book-intro">' . $bookContent . '</div>';
            }
        }
        if ($isPhotos) elog_render_gallery(getNS($ID), $bookPages);
        else elog_render_list(false, $bookPages);
    } elseif ($isEntryView) {
        include __DIR__ . '/entry.php';
    } else {
        $current_url = wl($ID, '', true, '&');
        echo '<div class="workspace-page-url"><button type="button" onclick="navigator.clipboard.writeText(this.dataset.url)" data-url="' . hsc($current_url) . '" title="Copy page URL">Copy page URL</button></div>';
        tpl_content(false);
    }
    ?>
    </div>
    <?php if (!$isPrint) tpl_includeFile('pagefooter.html'); ?>
</main></div></div>
<?php if (($isEntryView || $isBookView) && !$isPrint): ?>
<script>
(function () {
    var link = document.querySelector('[data-print-view]');
    if (!link) return;
    link.addEventListener('click', function (event) {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        var width = Math.min(960, screen.availWidth);
        var height = Math.min(900, screen.availHeight);
        var preview = window.open('about:blank', '_blank', 'popup=yes,resizable=yes,scrollbars=yes,width=' + width + ',height=' + height);
        var notice = link.parentElement.querySelector('.workspace-popup-notice');
        if (notice) notice.hidden = Boolean(preview);
        if (!preview) return;
        var referrer = preview.document.createElement('meta');
        referrer.name = 'referrer';
        referrer.content = 'no-referrer';
        preview.document.head.appendChild(referrer);
        preview.opener = null;
        preview.location.replace(link.href);
    });
}());
</script>
<?php endif; ?>
<?php if ($isBookView && !$isPrint): ?>
<script>
(function () {
    function focusFind() {
        if (location.hash !== '#elog-find') return;
        var input = document.querySelector('.elog-list-controls input[name="find_id"]');
        if (input) input.focus();
    }
    window.addEventListener('hashchange', focusFind);
    focusFind();
}());
</script>
<?php endif; ?>
<?php if (!$isPrint): ?>
<script>
(function () {
    var menu = document.querySelector('[data-theme-menu]');
    if (!menu) return;
    var label = menu.querySelector('[data-theme-label]');
    var swatch = menu.querySelector('[data-theme-current-swatch]');
    var options = menu.querySelectorAll('[data-theme-option]');
    function applyTheme(key, name) {
        document.documentElement.setAttribute('data-theme', key);
        document.cookie = 'elog_theme=' + encodeURIComponent(key) + ';path=/;max-age=31536000;SameSite=Lax';
        if (label && name) label.textContent = name;
        if (swatch) swatch.className = 'theme-swatch theme-swatch-' + key;
        options.forEach(function (btn) {
            btn.setAttribute('aria-checked', String(btn.getAttribute('data-theme-option') === key));
        });
    }
    options.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var key = btn.getAttribute('data-theme-option');
            var nameEl = btn.querySelector('.theme-option-name');
            applyTheme(key, nameEl ? nameEl.textContent : key);
            menu.removeAttribute('open');
        });
    });
    document.addEventListener('click', function (ev) {
        if (menu.hasAttribute('open') && !menu.contains(ev.target)) {
            menu.removeAttribute('open');
        }
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && menu.hasAttribute('open')) {
            menu.removeAttribute('open');
        }
    });
}());
(function () {
    var langMenu = document.querySelector('[data-lang-menu]');
    if (!langMenu) return;
    var langLabel = langMenu.querySelector('[data-lang-label]');
    var langOptions = langMenu.querySelectorAll('[data-lang-option]');
    function syncLangMenu(key) {
        langOptions.forEach(function (btn) {
            var active = btn.getAttribute('data-lang-option') === key;
            btn.setAttribute('aria-checked', String(active));
            if (active && langLabel) {
                var shortLabel = btn.getAttribute('data-lang-short');
                var nameEl = btn.querySelector('.theme-option-name');
                langLabel.textContent = shortLabel || (nameEl ? nameEl.textContent : key);
            }
        });
    }
    window.elogSyncLangMenu = syncLangMenu;
    langOptions.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var key = btn.getAttribute('data-lang-option');
            syncLangMenu(key);
            langMenu.removeAttribute('open');
            if (typeof window.elogSwitchLanguage === 'function') {
                window.elogSwitchLanguage(key);
                return;
            }
            var u = new URL(window.location.href);
            u.searchParams.set('elog_lang', key);
            window.location.assign(u.toString());
        });
    });
    document.addEventListener('click', function (ev) {
        if (langMenu.hasAttribute('open') && !langMenu.contains(ev.target)) {
            langMenu.removeAttribute('open');
        }
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && langMenu.hasAttribute('open')) {
            langMenu.removeAttribute('open');
        }
    });
}());
</script>
<?php endif; ?>
<?php if (!$isPrint): ?>
<footer class="workspace-wrap workspace-footer footer">
    <div class="license-badge"><?php tpl_license('button', true, false, false); ?></div>
    <p>ELOG theme by <a class="theme-credit" href="mailto:lim+elog-contact@cns.s.u-tokyo.ac.jp">Bong-Hwi Lim (UTokyo)</a><br>Driver: DokuWiki</p>
</footer>
<div class="no"><?php tpl_indexerWebBug() ?></div>
<?php endif; ?>
</body></html>
