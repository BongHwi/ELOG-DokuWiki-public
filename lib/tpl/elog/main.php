<?php
/** DokuWiki ELOG workspace template. */
if (!defined('DOKU_INC')) die();

global $ACT;
require_once __DIR__ . '/elog_functions.php';
require_once __DIR__ . '/workspace_directory.php';
elog_handle_actions();
elog_handle_logbook_admin();
elog_handle_delete_page();

$isHomePage = ($ID == $conf['start'] && $ACT === 'show' && empty($REV) && empty($DATE_AT));
$isHelpNs = ($ID === 'help' || strncmp($ID, 'help:', 5) === 0);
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
if (!$isPrint) elog_workspace_handle_tags();
$fixedWidth = isset($_COOKIE['elog_fixed_width']) && $_COOKIE['elog_fixed_width'] === '1';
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
if ($isEntryView) {
    $entryData = elog_get_entry_data($ID);
    $entrySubject = $entryData['subject'] ?: (p_get_metadata($ID, 'title') ?: noNS($ID));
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
<html<?php echo !$isPrint ? ' data-theme="graphite"' : '' ?> lang="<?php echo hsc($conf['lang']) ?>" dir="<?php echo hsc($lang['direction']) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php tpl_pagetitle() ?> [<?php echo hsc($conf['title']) ?>]</title>
    <link href="<?php echo hsc(elog_frontend_asset_url('bootstrap-5.3.3/css/bootstrap.min.css', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css')); ?>" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <?php tpl_metaheaders(); echo tpl_favicon(array('favicon', 'mobile')); tpl_includeFile('meta.html'); ?>
    <?php
    $stylesheets = ['css/workspace.css', 'css/directory.css', 'css/entries.css'];
    if ($isBookView && !$isPrint) $stylesheets[] = 'book-base.css';
    if (!$isPrint) $stylesheets[] = 'workspace-theme.css';
    if ($isBookView && !$isPrint) $stylesheets[] = 'css/book-list.css';
    $stylesheets[] = 'css/book-shell.css';
    foreach ($stylesheets as $stylesheet):
        $styleUrl = tpl_basedir() . $stylesheet . '?v=' . (string) @filemtime(__DIR__ . '/' . $stylesheet);
    ?>
    <link rel="stylesheet" href="<?php echo hsc($styleUrl) ?>">
    <?php endforeach; ?>
    <style>.elog-workspace .page-content-entry { font-size: <?php echo hsc($entryFontSize) ?>; }</style>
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
        </nav>
        <div class="workspace-account">
            <?php if (empty($INFO['userinfo'])): ?><a href="<?php echo wl($ID, 'do=login') ?>">Login</a><?php else: ?>
            <details class="workspace-menu workspace-user-menu"><summary aria-label="User menu"><?php echo hsc($INFO['userinfo']['name']) ?></summary><div class="workspace-menu-panel">
                <a href="<?php echo wl($ID, 'do=profile') ?>">Profile</a>
                <?php if (!empty($INFO['isadmin'])): ?><a href="<?php echo wl($ID, 'do=index') ?>">Index</a><a href="<?php echo wl($ID, 'do=admin') ?>">Configure</a><?php endif; ?>
                <a href="<?php echo wl($ID, 'do=logout&sectok='.getSecurityToken()) ?>">Logout</a>
            </div></details><?php endif; ?>
        </div>
    </div>
</header>
<?php if ($isEntryView): ?><div class="workspace-entry-heading"><div class="workspace-wrap"><h1><?php echo hsc($entrySubject) ?></h1><span>Entry #<?php echo hsc(noNS($ID)) ?></span></div></div><?php endif; ?>
<?php if ($bookReadable || !empty($INFO['isadmin']) || ($ACT === 'show' && !empty($INFO['exists']) && $readable && ($isLogEntry || $isBook))): ?>
<div class="workspace-actions action-row"><div class="workspace-wrap workspace-action-row action-links">
    <?php if ($bookReadable): ?>
    <nav class="workspace-book-actions" aria-label="Logbook actions">
        <?php if (elog_can_post(getNS($bookId))): ?><a class="workspace-primary action-primary" href="<?php echo wl($bookId, 'do=newlog') ?>">New Log</a><?php endif; ?>
        <a href="<?php echo wl($bookId, elog_list_state()) ?>#elog-find">Find</a>
        <span class="workspace-section-links section-links" role="group" aria-label="Logbook sections"><a class="workspace-section-link" href="<?php echo wl($bookId, elog_list_state()) ?>"<?php echo $isBookView && !$isPhotos && !$isRootPlots ? ' aria-current="page"' : '' ?>>Entries <span><?php echo count($bookPages) ?></span></a>
        <a class="workspace-section-link" href="<?php echo wl($bookId, 'do=photos') ?>"<?php echo $isPhotos ? ' aria-current="page"' : '' ?>>Photos <span><?php echo $photoCount ?></span></a>
        <a class="workspace-section-link" href="<?php echo wl($bookId, 'do=rootplots') ?>"<?php echo $isRootPlots ? ' aria-current="page"' : '' ?>>ROOT plots <span><?php echo $plotCount ?></span></a></span>
    </nav>
    <?php endif; ?>
    <?php if ($isHomePage && !empty($INFO['isadmin'])): ?>
    <form method="post" action="<?php echo wl($ID) ?>" class="workspace-new-book">
        <input type="hidden" name="do" value="add_logbook">
        <input type="hidden" name="sectok" value="<?php echo getSecurityToken() ?>">
        <input type="text" name="new_logbook_name" aria-label="New logbook name" placeholder="Logbook name" required>
        <button type="submit">New Logbook</button>
    </form>
    <?php endif; ?>
    <nav class="workspace-page-actions" aria-label="Page actions">
        <?php if ($isEntryView && elog_can_post(getNS($ID))): ?><a href="<?php echo wl($ID, 'do=reply') ?>">Reply</a><?php if (elog_can_upload(getNS($ID))): ?><a href="<?php echo wl($ID, 'do=attach') ?>">Add Attachment</a><?php endif; ?><?php endif; ?>
        <?php if (($isEntryView || $isBookView)): ?><a href="<?php echo wl($ID, $printQuery) ?>" target="_blank" rel="noopener noreferrer" data-print-view aria-label="Print / PDF (opens in a new window)">Print / PDF</a><span class="workspace-popup-notice" role="status" hidden>Allow pop-ups for this site, then select Print / PDF again.</span><?php endif; ?>
        <?php if ($isBookView && (!empty($INFO['exists']) || !empty($INFO['isadmin']))): ?><details class="workspace-menu workspace-book-menu"><summary aria-label="More logbook actions">⋯</summary><div class="workspace-menu-panel"><?php endif; ?>
        <?php if ($ACT === 'show' && !empty($INFO['exists']) && $readable && !plugin_isdisabled('dw2pdf')): ?>
            <?php if ($isLogEntry): ?><a href="<?php echo wl($ID, ['do' => 'export_pdf', 'rev' => $REV]) ?>">Entry PDF</a><?php elseif ($isBook): ?><a href="<?php echo wl($ID, ['do' => 'export_pdfns', 'book_ns' => getNS($ID), 'book_title' => getNS($ID), 'book_skipforbiddenpages' => 1]) ?>">Logbook PDF</a><?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($INFO['isadmin'])): ?><a href="<?php echo wl($ID, 'do=edit') ?>">Edit</a>
            <?php if ($delete_view_digest !== ''): ?><form method="post" action="<?php echo wl($ID) ?>" onsubmit="return confirm('Delete this page?');"><input type="hidden" name="do" value="delete_page"><input type="hidden" name="source_digest" value="<?php echo hsc($delete_view_digest) ?>"><input type="hidden" name="sectok" value="<?php echo getSecurityToken() ?>"><button type="submit">Delete</button></form><?php endif; ?>
        <?php endif; ?>
        <?php if ($isBookView && !empty($INFO['exists'])): ?><details class="workspace-book-information"><summary>Book information</summary><div><?php tpl_content(false); ?></div></details><?php endif; ?>
        <?php if ($isBookView && (!empty($INFO['exists']) || !empty($INFO['isadmin']))): ?></div></details><?php endif; ?>
    </nav>
    <label class="workspace-width"><input type="checkbox" <?php echo $fixedWidth ? 'checked' : '' ?> onchange="document.cookie='elog_fixed_width='+(this.checked?'1':'0')+';path=/;max-age=31536000';location.reload();"> Desktop width</label>
</div></div>
<?php endif; ?>
<?php endif; ?>
<div class="workspace-viewport"><div class="workspace-layout<?php echo $fixedWidth && !$isPrint ? ' desktop-width' : '' ?>"><main class="workspace-wrap workspace-main<?php echo $fixedWidth && !$isPrint ? ' desktop-width' : '' ?>" id="main">
    <?php if ($isPrint): ?><div class="workspace-print-bar"><span>Print preview</span><button type="button" onclick="window.print()">Print</button></div><?php if ($isEntryView): ?><h1><?php echo hsc($entrySubject) ?></h1><?php endif; ?><?php endif; ?>
    <?php tpl_flush(); if (!$isPrint) tpl_includeFile('pageheader.html'); ?>
    <div class="page-content<?php echo $isHomePage ? ' page-content-home' : ($isLogEntry ? ' page-content-entry' : '') ?>">
    <?php
    if ($isPrint && $isBookView) {
        echo '<h1>' . hsc($bookTitle) . '</h1>';
        elog_render_list(true, $bookPages);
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
        elog_workspace_render_home();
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
        if ($isPhotos) elog_render_gallery(getNS($ID), $bookPages);
        else elog_render_list(false, $bookPages);
    } else {
        if (!$isPrint) {
            $current_url = wl($ID, '', true, '&');
            echo '<div class="workspace-page-url"><button type="button" onclick="navigator.clipboard.writeText(this.dataset.url)" data-url="' . hsc($current_url) . '" title="Copy page URL">Copy page URL</button></div>';
        }
        if ($isEntryView) {
            elog_render_view_metadata();
            if (!$isPrint) elog_render_thread_context($ID);
            ob_start(); tpl_content(false); $content = ob_get_clean();
            $content = preg_replace('~\A(\s*)<p>\s*\n(?:[ \t]*(?:Type|Category|Tags|Author|ReplyTo|RootPlots|Subject):[^\n]*\n)+\s*</p>~i', '$1', $content, 1);
            // The workspace heading replaces only the generated heading with the same subject.
            $content = preg_replace_callback('~<h1\b[^>]*>.*?</h1>~is', function ($match) use ($entrySubject) {
                $heading = trim(html_entity_decode(strip_tags($match[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                return $heading === trim($entrySubject) ? '' : $match[0];
            }, $content, 1);
            echo $content;
            elog_render_attachments($ID); elog_render_root_plots($ID);
        } else {
            tpl_content(false);
        }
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
<footer class="workspace-wrap workspace-footer footer">
    <div class="license-badge"><?php tpl_license('button', true, false, false); ?></div>
    <p>ELOG theme by <a class="theme-credit" href="mailto:lim+elog-contact@cns.s.u-tokyo.ac.jp">Bong-Hwi Lim (UTokyo)</a><br>Driver: DokuWiki</p>
</footer>
<div class="no"><?php tpl_indexerWebBug() ?></div>
<?php endif; ?>
</body></html>
