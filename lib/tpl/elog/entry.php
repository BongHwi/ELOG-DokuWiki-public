<?php
/** The shared workspace document layout, with native wiki actions and content. */
if (!defined('DOKU_INC')) die();
if (!$isPrint): ?>
<?php if ($bookReadable): ?><a class="back" href="<?php echo wl($bookId, elog_list_state()) ?>">← <?php echo hsc($bookTitle) ?></a><?php endif; ?>
<?php elog_render_thread_context($ID); ?>
<article class="detail sheet workspace-entry">
    <header class="entry-title">
        <a class="entry-ref" href="<?php echo hsc(wl($ID, '', true, '&')) ?>" title="Copy entry URL" aria-label="Copy URL for entry #<?php echo hsc(noNS($ID)) ?>">#<?php echo hsc(noNS($ID)) ?></a>
        <span class="entry-copy-status" role="status"></span>
        <h1><?php echo hsc($entrySubject) ?></h1>
        <?php if ($entryData['tags'] !== ''): ?><div class="tags"><?php elog_render_entry_tags($bookId, $entryData['tags']); ?></div><?php endif; ?>
        <nav class="entry-actions" aria-label="Entry actions">
            <?php if (elog_can_post(getNS($ID))): ?><a class="entry-primary" href="<?php echo wl($ID, 'do=reply') ?>">Reply</a>
                <?php if (elog_can_upload(getNS($ID))): ?><a href="<?php echo wl($ID, 'do=attach') ?>">Add Attachment</a><?php endif; ?>
            <?php endif; ?>
            <?php elog_render_print_link($ID, $printQuery); ?>
            <?php if (elog_can_edit_entries()): ?>
            <details class="workspace-menu entry-more"><summary aria-label="Manage entry">⋯</summary><div class="workspace-menu-panel">
                <?php elog_render_page_edit_actions($ID, $delete_view_digest); ?>
            </div></details>
            <?php endif; ?>
        </nav>
    </header>
<?php endif;
elog_render_view_metadata($entryData, $isPrint);
if (!$isPrint): ?>
    <script>
    if (document.querySelector('.workspace-layout').clientWidth <= 750) document.querySelector('.entry-panel').open = false;
    document.querySelector('.entry-title .entry-ref').addEventListener('click', async function (event) {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        try {
            await navigator.clipboard.writeText(this.href);
            document.querySelector('.entry-copy-status').textContent = 'Link copied';
        } catch {
            window.prompt('Copy entry URL', this.href);
        }
    });
    </script>
    <div class="entry-material">
<?php endif;
// Keep the wiki renderer, plugins and page-relative links. Strip only the ELOG
// header and subject already represented in the document heading.
ob_start(); tpl_content(false); $content = ob_get_clean();
$content = preg_replace('~\A(\s*)<p>\s*\n(?:[ \t]*(?:Type|Category|Tags|Author|ReplyTo|RootPlots|Subject):[^\n]*\n)+\s*</p>~i', '$1', $content, 1);
$content = preg_replace_callback('~<h1\b[^>]*>.*?</h1>~is', function ($match) use ($entrySubject) {
    $heading = trim(html_entity_decode(strip_tags($match[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return $heading === trim($entrySubject) ? '' : $match[0];
}, $content, 1);
echo '<div class="copy">' . $content . '</div>';
if ($isPrint) {
    elog_render_attachments($ID);
    elog_render_root_plots($ID, true);
} else {
    elog_render_detail_attachments($ID);
    echo '</div></article>';
    if ($entryData['root_plots'] !== '' || !empty(elog_attachment_files(getNS($ID))[noNS($ID)])):
?>
<dialog id="entry-zoom" aria-labelledby="entry-zoom-title"><header><span id="entry-zoom-title" class="type-file"></span><form method="dialog"><button>Close</button></form></header><div class="zoom-content"></div></dialog>
<script>
(function () {
    const dialog = document.getElementById('entry-zoom');
    const content = dialog.querySelector('.zoom-content');
    let tile;
    document.querySelector('.entry-material').addEventListener('click', function (event) {
        const trigger = event.target.closest('.elog-plot-enlarge, a.media-tile.photo');
        if (!trigger || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const plot = document.getElementById(trigger.dataset.elogPlotTarget);
        const image = trigger.querySelector('img');
        if (!plot && !image) return;
        event.preventDefault();
        tile = plot && plot.parentElement;
        document.getElementById('entry-zoom-title').textContent = plot ? plot.dataset.elogRootPath : image.alt;
        content.append(plot || image.cloneNode(true));
        dialog.showModal();
    });
    dialog.addEventListener('close', function () {
        if (tile) tile.prepend(content.firstElementChild);
        content.replaceChildren();
        tile = null;
    });
}());
</script>
<?php endif;
}
