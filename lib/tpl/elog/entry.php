<?php
/** The shared workspace document layout, with native wiki actions and content. */
if (!defined('DOKU_INC')) die();
if (!$isPrint): ?>
<?php if ($bookReadable): ?><a class="back" href="<?php echo wl($bookId, elog_list_state()) ?>">← <?php echo hsc($bookTitle) ?></a><?php endif; ?>
<?php elog_render_thread_context($ID); ?>
<?php
$hasTranslationBanner = $entryTranslationHelper && ($entryTranslation !== null || $entryAutoTranslateLang !== null || $entryTranslationNotice !== '');
?>
<article class="detail sheet workspace-entry">
    <header class="entry-title">
        <div class="entry-title-row">
            <div class="entry-heading">
                <a class="entry-ref" href="<?php echo hsc(wl($ID, '', true, '&')) ?>" title="Copy entry URL" aria-label="Copy URL for entry #<?php echo hsc(noNS($ID)) ?>">#<?php echo hsc(noNS($ID)) ?></a>
                <span class="entry-copy-status" role="status"></span>
                <h1 id="elog-entry-title"<?php if ($entryTranslation !== null) echo ' lang="' . hsc($elogSelectedLanguage) . '"' ?>><?php echo hsc($entrySubject) ?><?php if ($entryTranslation !== null): ?> <span class="entry-translation-label" lang="<?php echo hsc($entryTranslationLocale) ?>"><?php echo hsc($entryTranslationCopy['label']) ?></span><?php endif; ?></h1>
            </div>
        </div>
        <?php if ($entryTranslationHelper): ?>
        <div class="entry-translation-banner<?php echo $entryAutoTranslateLang !== null ? ' entry-translation-banner-pending' : ($entryTranslation === null && $entryTranslationNotice !== '' ? ' entry-translation-banner-notice' : '') ?>" id="elog-translation-banner" role="<?php echo $entryTranslation !== null ? 'note' : 'status' ?>" lang="<?php echo hsc($entryTranslationLocale) ?>"<?php echo !$hasTranslationBanner ? ' hidden' : '' ?>>
            <span class="entry-translation-banner-text" id="elog-translation-banner-msg">
                <?php if ($entryTranslation !== null): ?>
                    <strong><?php echo hsc($entryTranslationCopy['banner']) ?></strong>
                    <?php if (!empty($entryTranslation['model'])): ?>
                    <span class="entry-translation-meta">(<?php echo hsc($entryTranslation['profile'] . ' · ' . $entryTranslation['model']) ?>)</span>
                    <?php endif; ?>
                <?php elseif ($entryAutoTranslateLang !== null): ?>
                    <?php echo hsc($entryTranslationCopy['auto_translating']) ?>
                <?php elseif ($entryTranslationNotice !== ''): ?>
                    <?php echo hsc($entryTranslationNotice) ?>
                <?php endif; ?>
            </span>
            <div class="entry-translation-banner-actions">
                <a class="btn btn-sm btn-outline-secondary elog-view-original-link" id="elog-view-original-btn" href="<?php echo hsc(wl($ID, ['elog_lang' => 'original'], false, '&')) ?>"<?php echo ($entryTranslation === null && $entryAutoTranslateLang === null) ? ' hidden' : '' ?>><?php echo hsc($entryAutoTranslateLang !== null ? $entryTranslationCopy['keep_original'] : $entryTranslationCopy['view_original']) ?></a>
                <?php if (!$isPrint && $canRequestTranslation && in_array($entryTranslationStatus, ['missing', 'stale'], true) && $entryTranslationHash !== '' && $entryAutoTranslateLang === null): ?>
                <form method="post" action="<?php echo hsc(wl($ID, '', false, '&')) ?>" class="entry-translation-request">
                    <input type="hidden" name="id" value="<?php echo hsc($ID) ?>">
                    <input type="hidden" name="elog_translate_action" value="translate">
                    <input type="hidden" name="entry" value="<?php echo hsc($ID) ?>">
                    <input type="hidden" name="language" value="<?php echo hsc($elogSelectedLanguage) ?>">
                    <input type="hidden" name="source_hash" value="<?php echo hsc($entryTranslationHash) ?>">
                    <input type="hidden" name="request_key" value="<?php echo hsc(bin2hex(random_bytes(16))) ?>">
                    <input type="hidden" name="sectok" value="<?php echo hsc(getSecurityToken()) ?>">
                    <button type="submit" class="btn btn-sm btn-primary" onclick="this.disabled=true;this.textContent=<?php echo hsc(json_encode($entryTranslationCopy['translating'], JSON_UNESCAPED_UNICODE)) ?>;this.form.submit();">
                        <?php echo hsc($entryTranslationStatus === 'stale' ? $entryTranslationCopy['refresh'] : $entryTranslationCopy['translate']) ?>
                    </button>
                </form>
                <?php endif; ?>
                <?php if (!$isPrint && $canManageTranslation && $entryAdminProfiles && $entryTranslationHash !== ''): ?>
                <details class="entry-retranslate-menu" id="elog-retranslate-menu"<?php echo $entryTranslation === null ? ' hidden' : '' ?>>
                    <summary class="btn btn-sm btn-outline-secondary"><?php echo hsc($entryTranslationCopy['retranslate']) ?></summary>
                    <form method="post" action="<?php echo hsc(wl($ID, '', false, '&')) ?>" class="entry-retranslate-panel" id="elog-retranslate-form">
                        <input type="hidden" name="id" value="<?php echo hsc($ID) ?>">
                        <input type="hidden" name="elog_translate_action" value="admin_retranslate">
                        <input type="hidden" name="entry" value="<?php echo hsc($ID) ?>">
                        <input type="hidden" name="language" value="<?php echo hsc($elogSelectedLanguage) ?>" id="elog-retranslate-lang">
                        <input type="hidden" name="source_hash" value="<?php echo hsc($entryTranslationHash) ?>">
                        <input type="hidden" name="request_key" value="<?php echo hsc(bin2hex(random_bytes(16))) ?>">
                        <input type="hidden" name="sectok" value="<?php echo hsc(getSecurityToken()) ?>">
                        <label><?php echo hsc($entryTranslationCopy['service']) ?>
                            <select name="profile">
                                <?php foreach ($entryAdminProfiles as $pKey => $pInfo): ?>
                                <option value="<?php echo hsc($pKey) ?>"<?php echo (($entryTranslation['profile'] ?? '') === $pKey ? ' selected' : '') ?>><?php echo hsc($pKey . ' · ' . $pInfo['model']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="submit" class="btn btn-sm btn-primary" id="elog-retranslate-submit"><?php echo hsc($entryTranslationCopy['retranslate_submit']) ?></button>
                    </form>
                </details>
                <?php endif; ?>
                <?php if ($entryAutoTranslateLang !== null): ?>
                <form method="post" action="<?php echo hsc(wl($ID, '', false, '&')) ?>" id="elog-auto-translate-form" class="entry-translation-request">
                    <input type="hidden" name="id" value="<?php echo hsc($ID) ?>">
                    <input type="hidden" name="elog_translate_action" value="translate">
                    <input type="hidden" name="entry" value="<?php echo hsc($ID) ?>">
                    <input type="hidden" name="language" value="<?php echo hsc($entryAutoTranslateLang) ?>">
                    <input type="hidden" name="source_hash" value="<?php echo hsc($entryTranslationHash) ?>">
                    <input type="hidden" name="request_key" value="<?php echo hsc(bin2hex(random_bytes(16))) ?>">
                    <input type="hidden" name="sectok" value="<?php echo hsc(getSecurityToken()) ?>">
                    <noscript><button type="submit" class="btn btn-sm btn-primary"><?php echo hsc($entryTranslationStatus === 'stale' ? $entryTranslationCopy['refresh'] : $entryTranslationCopy['translate']) ?></button></noscript>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <script>
        (function () {
            if (!window.fetch) return;
            var entryId = <?php echo json_encode($ID, JSON_UNESCAPED_UNICODE) ?>;
            var endpoint = <?php echo json_encode(wl($ID, '', false, '&'), JSON_UNESCAPED_UNICODE) ?>;
            var banner = document.getElementById('elog-translation-banner');
            var msg = document.getElementById('elog-translation-banner-msg');
            var headerControls = document.getElementById('elog-header-lang-controls');
            var viewOrigBtn = document.getElementById('elog-view-original-btn');
            var retranslateMenu = document.getElementById('elog-retranslate-menu');
            var retranslateLang = document.getElementById('elog-retranslate-lang');
            var bannerActions = banner ? banner.querySelector('.entry-translation-banner-actions') : null;
            var dynamicManualBtn = null;
            function clearDynamicManualBtn() {
                if (dynamicManualBtn && dynamicManualBtn.parentNode) dynamicManualBtn.parentNode.removeChild(dynamicManualBtn);
                dynamicManualBtn = null;
            }
            function clearStaticManualForm() {
                if (!bannerActions) return;
                bannerActions.querySelectorAll('form.entry-translation-request:not(#elog-auto-translate-form)').forEach(function (f) { f.hidden = true; });
            }

            var activeJobId = 0;

            function syncSelects(lang) {
                if (typeof window.elogSyncLangMenu === 'function') window.elogSyncLangMenu(lang);
                if (retranslateLang && lang !== 'original') retranslateLang.value = lang;
            }

            function blockSelector() { return ':scope > p, :scope > h1, :scope > h2, :scope > h3, :scope > h4, :scope > h5, :scope > h6, :scope > ul, :scope > ol, :scope > blockquote'; }

            function snapshotBlocks(container) {
                return Array.from(container.querySelectorAll(blockSelector())).map(function (el) { return el.textContent; });
            }

            function applyProgressiveHtml(copyEl, newHtml, prevSnap, isDone) {
                copyEl.innerHTML = newHtml;
                var blocks = Array.from(copyEl.querySelectorAll(blockSelector()));
                var lastChanged = -1;
                blocks.forEach(function (el, idx) {
                    if (prevSnap && prevSnap[idx] !== undefined && prevSnap[idx] !== el.textContent) {
                        el.classList.add('elog-tr-flash');
                        lastChanged = idx;
                    }
                });
                if (!isDone) {
                    blocks.forEach(function (el, idx) {
                        if (idx > lastChanged && prevSnap && prevSnap[idx] === el.textContent) {
                            el.classList.add('elog-tr-pending-block');
                        }
                    });
                }
            }

            function renderTitle(title, lang, locale, labelCopy) {
                var h1 = document.getElementById('elog-entry-title');
                if (!h1) return;
                if (lang === 'original') {
                    h1.removeAttribute('lang');
                    h1.textContent = title;
                    return;
                }
                h1.setAttribute('lang', lang);
                h1.textContent = title + ' ';
                var badge = document.createElement('span');
                badge.className = 'entry-translation-label';
                badge.setAttribute('lang', locale);
                badge.textContent = labelCopy;
                h1.appendChild(badge);
            }

            function setBannerReady(bannerCopy, viewOrigCopy, profile, model) {
                clearDynamicManualBtn();
                clearStaticManualForm();
                if (banner) {
                    banner.hidden = false;
                    banner.classList.remove('entry-translation-banner-pending', 'entry-translation-banner-notice');
                    banner.setAttribute('role', 'note');
                }
                if (viewOrigBtn) { viewOrigBtn.hidden = false; viewOrigBtn.textContent = viewOrigCopy; }
                if (retranslateMenu) retranslateMenu.hidden = false;
                if (msg) {
                    msg.textContent = '';
                    var strong = document.createElement('strong');
                    strong.textContent = bannerCopy;
                    msg.appendChild(strong);
                    if (model) {
                        var meta = document.createElement('span');
                        meta.className = 'entry-translation-meta';
                        meta.textContent = '(' + (profile ? profile + ' · ' : '') + model + ')';
                        msg.appendChild(meta);
                    }
                }
            }

            function updateUrl(lang) {
                if (!window.history || !window.history.replaceState) return;
                var url = new URL(window.location.href);
                url.searchParams.set('elog_lang', lang);
                window.history.replaceState(null, '', url.toString());
            }

            function runChunkedTranslation(params) {
                var jobId = ++activeJobId;
                clearDynamicManualBtn();
                clearStaticManualForm();
                var copyEl = document.getElementById('elog-entry-copy');
                if (banner) {
                    banner.hidden = false;
                    banner.classList.add('entry-translation-banner-pending');
                    banner.classList.remove('entry-translation-banner-notice');
                    banner.setAttribute('role', 'status');
                }
                if (viewOrigBtn) { viewOrigBtn.hidden = false; viewOrigBtn.textContent = params.copy.keep_original; }
                if (retranslateMenu) retranslateMenu.hidden = true;
                if (msg) msg.textContent = params.copy.auto_translating;

                function step(chunkIndex) {
                    if (jobId !== activeJobId) return;
                    var prevSnap = copyEl ? snapshotBlocks(copyEl) : null;
                    var fd = new FormData();
                    fd.append('id', entryId);
                    fd.append('elog_translate_action', 'translate');
                    fd.append('elog_ajax', '1');
                    fd.append('entry', entryId);
                    fd.append('language', params.language);
                    fd.append('source_hash', params.source_hash);
                    fd.append('request_key', params.request_key);
                    fd.append('sectok', params.sectok);
                    fd.append('chunk_index', String(chunkIndex));
                    fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
                        .then(function (res) {
                            if (jobId !== activeJobId) return;
                            if (!res || !res.ok) {
                                if (msg) msg.textContent = (res && res.message) ? res.message : params.copy.auto_failed;
                                if (banner) banner.classList.remove('entry-translation-banner-pending');
                                return;
                            }
                            if (typeof res.title === 'string') {
                                renderTitle(res.title, params.language, params.locale, params.copy.label);
                            }
                            if (copyEl && typeof res.html === 'string') {
                                copyEl.setAttribute('lang', params.language);
                                applyProgressiveHtml(copyEl, res.html, prevSnap, !!res.done);
                            }
                            if (!res.done) {
                                if (msg && res.total_chunks > 1) {
                                    msg.textContent = params.copy.auto_translating + ' (' + res.chunk + '/' + res.total_chunks + ')';
                                }
                                step(chunkIndex + 1);
                                return;
                            }
                            setBannerReady(params.copy.banner, params.copy.view_original, res.profile || '', res.model || '');
                            updateUrl(params.language);
                        })
                        .catch(function () {
                            if (jobId !== activeJobId) return;
                            if (msg) msg.textContent = params.copy.auto_failed;
                            if (banner) banner.classList.remove('entry-translation-banner-pending');
                        });
                }
                step(0);
            }

            function switchLanguage(lang) {
                activeJobId++;
                var fd = new FormData();
                fd.append('id', entryId);
                fd.append('elog_translate_action', 'fetch_view');
                fd.append('elog_ajax', '1');
                fd.append('entry', entryId);
                fd.append('language', lang);
                fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
                    .then(function (res) {
                        if (!res || !res.ok) {
                            var u = new URL(window.location.href);
                            u.searchParams.set('elog_lang', lang);
                            window.location.assign(u.toString());
                            return;
                        }
                        syncSelects(lang);
                        var copyEl = document.getElementById('elog-entry-copy');
                        var prevSnap = copyEl ? snapshotBlocks(copyEl) : null;
                        if (res.status === 'original') {
                            renderTitle(res.title, 'original', res.locale, '');
                            if (copyEl) {
                                copyEl.removeAttribute('lang');
                                applyProgressiveHtml(copyEl, res.html, prevSnap, true);
                            }
                            if (banner) banner.hidden = true;
                            if (headerControls) headerControls.hidden = false;
                            updateUrl('original');
                            return;
                        }
                        if (res.status === 'ready') {
                            renderTitle(res.title, lang, res.locale, res.copy.label);
                            if (copyEl) {
                                copyEl.setAttribute('lang', lang);
                                applyProgressiveHtml(copyEl, res.html, prevSnap, true);
                            }
                            setBannerReady(res.copy.banner, res.copy.view_original, res.profile || '', res.model || '');
                            updateUrl(lang);
                            return;
                        }
                        renderTitle(res.title, 'original', res.locale, '');
                        if (copyEl && typeof res.html === 'string') {
                            copyEl.removeAttribute('lang');
                            copyEl.innerHTML = res.html;
                        }
                        updateUrl(lang);
                        if (res.should_auto && res.source_hash && res.request_key && res.sectok) {
                            runChunkedTranslation({
                                language: lang, locale: res.locale, copy: res.copy,
                                source_hash: res.source_hash, request_key: res.request_key, sectok: res.sectok
                            });
                            return;
                        }
                        if (banner) {
                            banner.hidden = false;
                            banner.classList.remove('entry-translation-banner-pending');
                            banner.classList.add('entry-translation-banner-notice');
                        }
                        if (viewOrigBtn) viewOrigBtn.hidden = true;
                        if (retranslateMenu) retranslateMenu.hidden = true;
                        clearDynamicManualBtn();
                        clearStaticManualForm();
                        if (msg) msg.textContent = res.notice || '';
                        if (res.can_request && res.source_hash && res.request_key && res.sectok && bannerActions) {
                            dynamicManualBtn = document.createElement('button');
                            dynamicManualBtn.type = 'button';
                            dynamicManualBtn.className = 'btn btn-sm btn-primary';
                            dynamicManualBtn.textContent = res.status === 'stale' ? res.copy.refresh : res.copy.translate;
                            dynamicManualBtn.addEventListener('click', function () {
                                runChunkedTranslation({
                                    language: lang, locale: res.locale, copy: res.copy,
                                    source_hash: res.source_hash, request_key: res.request_key, sectok: res.sectok
                                });
                            });
                            bannerActions.appendChild(dynamicManualBtn);
                        }
                    })
                    .catch(function () {
                        var u = new URL(window.location.href);
                        u.searchParams.set('elog_lang', lang);
                        window.location.assign(u.toString());
                    });
            }

            window.elogSwitchLanguage = switchLanguage;
            if (viewOrigBtn) {
                viewOrigBtn.addEventListener('click', function (e) {
                    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
                    e.preventDefault();
                    switchLanguage('original');
                });
            }

            var retranslateForm = document.getElementById('elog-retranslate-form');
            var retranslateSubmit = document.getElementById('elog-retranslate-submit');
            if (retranslateForm) {
                retranslateForm.addEventListener('submit', function (e) {
                    e.preventDefault();
                    if (retranslateSubmit && retranslateSubmit.disabled) return;
                    var origBtnText = retranslateSubmit ? retranslateSubmit.textContent : '';
                    if (retranslateSubmit) {
                        retranslateSubmit.disabled = true;
                        retranslateSubmit.textContent = <?php echo json_encode($entryTranslationCopy['translating'], JSON_UNESCAPED_UNICODE) ?>;
                    }
                    var copyEl = document.getElementById('elog-entry-copy');
                    var prevSnap = copyEl ? snapshotBlocks(copyEl) : null;
                    var fd = new FormData(retranslateForm);
                    fd.append('elog_ajax', '1');
                    fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
                        .then(function (res) {
                            if (retranslateForm.elements.request_key && window.crypto) {
                                var a = new Uint8Array(16);
                                window.crypto.getRandomValues(a);
                                retranslateForm.elements.request_key.value = Array.from(a, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
                            }
                            if (retranslateSubmit) {
                                retranslateSubmit.disabled = false;
                                retranslateSubmit.textContent = origBtnText;
                            }
                            if (!res || !res.ok) {
                                if (msg) msg.textContent = (res && res.message) ? res.message : <?php echo json_encode($entryTranslationCopy['auto_failed'], JSON_UNESCAPED_UNICODE) ?>;
                                return;
                            }
                            var lang = res.language || (retranslateLang ? retranslateLang.value : 'ko');
                            if (typeof res.title === 'string') {
                                renderTitle(res.title, lang, <?php echo json_encode($entryTranslationLocale, JSON_UNESCAPED_UNICODE) ?>, <?php echo json_encode($entryTranslationCopy['label'], JSON_UNESCAPED_UNICODE) ?>);
                            }
                            if (copyEl && typeof res.html === 'string') {
                                copyEl.setAttribute('lang', lang);
                                applyProgressiveHtml(copyEl, res.html, prevSnap, true);
                            }
                            setBannerReady(<?php echo json_encode($entryTranslationCopy['banner'], JSON_UNESCAPED_UNICODE) ?>, <?php echo json_encode($entryTranslationCopy['view_original'], JSON_UNESCAPED_UNICODE) ?>, res.profile || '', res.model || '');
                            if (retranslateMenu) retranslateMenu.open = false;
                        })
                        .catch(function () {
                            if (retranslateSubmit) {
                                retranslateSubmit.disabled = false;
                                retranslateSubmit.textContent = origBtnText;
                            }
                            if (msg) msg.textContent = <?php echo json_encode($entryTranslationCopy['auto_failed'], JSON_UNESCAPED_UNICODE) ?>;
                        });
                });
            }

            function startAutoIfNeeded() {
                var autoForm = document.getElementById('elog-auto-translate-form');
                if (autoForm) {
                    runChunkedTranslation({
                        language: autoForm.elements.language.value,
                        locale: <?php echo json_encode($entryTranslationLocale, JSON_UNESCAPED_UNICODE) ?>,
                        copy: <?php echo json_encode($entryTranslationCopy, JSON_UNESCAPED_UNICODE) ?>,
                        source_hash: autoForm.elements.source_hash.value,
                        request_key: autoForm.elements.request_key.value,
                        sectok: autoForm.elements.sectok.value
                    });
                }
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', startAutoIfNeeded);
            } else {
                startAutoIfNeeded();
            }
        })();
        </script>
        <?php endif; ?>
        <?php if ($entryData['tags'] !== ''): ?><div class="tags"><?php elog_render_entry_tags($bookId, $entryData['tags']); ?></div><?php endif; ?>
        <nav class="entry-actions" aria-label="Entry actions">
            <?php if (elog_can_post(getNS($ID))): ?><a class="entry-primary" href="<?php echo wl($ID, 'do=reply') ?>">Reply</a>
                <?php if (elog_can_upload(getNS($ID))): ?><a href="<?php echo wl($ID, 'do=attach') ?>">Add Attachment</a><?php endif; ?>
            <?php endif; ?>
            <?php elog_render_print_link($ID, $printQuery); ?>
            <?php if (elog_can_edit_entries() || $canManageTranslation): ?>
            <details class="workspace-menu entry-more"><summary aria-label="Manage entry">⋯</summary><div class="workspace-menu-panel">
                <?php if (elog_can_edit_entries()) elog_render_page_edit_actions($ID, $delete_view_digest); ?>
                <?php if ($canManageTranslation): ?><a href="<?php echo hsc(wl($ID, ['do' => 'admin', 'page' => 'elogtranslate', 'entry' => $ID], false, '&')) ?>">Manage translations</a><?php endif; ?>
            </div></details>
            <?php endif; ?>
        </nav>
    </header>
<?php endif;
if ($isPrint && $entryTranslationNotice !== ''): ?>
<p class="entry-translation-status" role="status" lang="<?php echo hsc($entryTranslationLocale) ?>"><?php echo hsc($entryTranslationNotice) ?></p>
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
// Translations contain rendered body XHTML from the helper. The original path
// keeps the wiki renderer, plugins and page-relative links intact.
if ($entryTranslation !== null) {
    $content = $entryTranslation['html'];
} else {
    ob_start(); tpl_content(false); $content = ob_get_clean();
    $content = preg_replace('~\A(\s*)<p>\s*\n(?:[ \t]*(?:Type|Category|Tags|Author|ReplyTo|RootPlots|Subject):[^\n]*\n)+\s*</p>~i', '$1', $content, 1);
    $content = preg_replace_callback('~<h1\b[^>]*>.*?</h1>~is', function ($match) use ($entrySourceSubject) {
        $heading = trim(html_entity_decode(strip_tags($match[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $heading === trim($entrySourceSubject) ? '' : $match[0];
    }, $content, 1);
}
$translationLang = $entryTranslation !== null ? ' lang="' . hsc($elogSelectedLanguage) . '"' : '';
echo '<div class="copy" id="elog-entry-copy"' . $translationLang . '>' . $content . '</div>';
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
