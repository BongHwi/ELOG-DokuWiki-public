(function () {
    function loadScript(document, url) {
        return new Promise(function (resolve, reject) {
            const script = document.createElement('script');
            const timer = setTimeout(function () { reject(new Error('Editor resource loading timed out.')); }, 10000);
            script.src = url;
            script.onload = function () { clearTimeout(timer); resolve(); };
            script.onerror = function () { clearTimeout(timer); reject(new Error('Could not load editor resources.')); };
            document.head.appendChild(script);
        });
    }

    async function createConverter(base) {
        const frame = document.createElement('iframe');
        frame.hidden = true;
        frame.title = 'Editor conversion';
        document.body.appendChild(frame);
        const win = frame.contentWindow;
        const doc = frame.contentDocument;
        doc.open();
        doc.write('<!doctype html><html><head></head><body><form id="dw__editform"><textarea name="fck_wikitext"></textarea></form></body></html>');
        doc.close();
        win.DOKU_BASE = window.DOKU_BASE;
        win.JSINFO = Object.assign({ckg_template: '', ckg_dbl_click: false}, window.JSINFO || {});
        win.LANG = window.LANG || {plugins: {ckgedit: {}}};
        win.ckgedit_dwedit_reject = false;
        win.ckgedit_to_dwedit = false;
        win.ckgedit_xcl_styles = true;
        win.getComplexTables = function () { return false; };
        win.oDokuWiki_FCKEditorInstance = {oinsertHtmlCodeObj: {notes: {}}};
        await loadScript(doc, window.DOKU_BASE + 'lib/exe/jquery.php');
        await loadScript(doc, base + 'script.js');
        await loadScript(doc, base + 'scripts/parse_wiki-cmpr.js');
        return function (html) {
            const field = doc.querySelector('[name=fck_wikitext]');
            field.value = '\u0000';
            const parsed = new DOMParser().parseFromString(html, 'text/html');
            parsed.querySelectorAll('pre > code:only-child').forEach(function (code) {
                if (!code.attributes.length && !code.children.length) code.replaceWith(...code.childNodes);
            });
            win.CKEDITOR = {instances: {wiki__text: {getData: function () { return parsed.body.innerHTML; }}}};
            win.parse_wikitext('bakup');
            if (field.value === '\u0000') throw new Error('The editor did not return converted content.');
            const decoder = doc.createElement('textarea');
            const source = field.value.split(/(<(?:code|file)(?:\s[^>]*)?>[\s\S]*?<\/(?:code|file)>)/gi)
                .map(function (part, index) { return index % 2 ? part : part.replace(/^[ \t]+(?=[|^])/gm, ''); }).join('');
            return source.replace(/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]+);/gi, function (entity) {
                decoder.innerHTML = entity;
                return decoder.value;
            });
        };
    }

    document.querySelectorAll('[data-elog-editor]').forEach(function (editor) {
        const form = editor.closest('form');
        const input = editor.querySelector('textarea');
        const output = editor.querySelector('[data-editor-output]');
        const status = editor.querySelector('[data-editor-status]');
        const write = editor.querySelector('[data-editor-write]');
        const preview = editor.querySelector('[data-editor-preview]');
        const controls = editor.querySelector('.elog-editor-controls');
        const toolbar = editor.querySelector('.elog-editor-toolbar');
        const views = editor.querySelector('.elog-editor-views');
        let request = 0;
        let visual = null;
        let convert = null;
        let visualDirty = false;
        let visualLocked = false;
        let settingData = false;
        let mode = 'source';
        let sourceEdited = false;
        let userInteracted = false;

        controls.hidden = false;

        function format(action) {
            const start = input.selectionStart;
            const end = input.selectionEnd;
            const selected = input.value.slice(start, end);
            const formats = {
                bold: ['**', '**', 'bold text'], italic: ['//', '//', 'italic text'],
                heading: ['===== ', ' =====', 'Heading'], link: ['[[', ']]', 'https://example.org|Link text'],
                list: ['  * ', '', 'List item'], code: ['<code>\n', '\n</code>', 'Code']
            };
            const parts = formats[action];
            if (!parts) return;
            const text = selected || parts[2];
            input.setRangeText(parts[0] + text + parts[1], start, end, 'end');
            input.focus();
            input.setSelectionRange(start + parts[0].length, start + parts[0].length + text.length);
            input.dispatchEvent(new Event('input', {bubbles: true}));
        }

        editor.querySelectorAll('[data-editor-format]').forEach(function (button) {
            button.addEventListener('click', function () { format(button.dataset.editorFormat); });
        });
        input.addEventListener('keydown', function (event) {
            if (!(event.ctrlKey || event.metaKey) || event.altKey) return;
            const action = {b: 'bold', i: 'italic'}[event.key.toLowerCase()];
            if (action) { event.preventDefault(); format(action); }
        });
        input.addEventListener('input', function () {
            sourceEdited = true;
            request++;
            if (mode === 'source') status.textContent = '';
        });

        function syncVisual() {
            if (!visual || !visualDirty) return;
            const value = convert(visual.getData());
            if (typeof value !== 'string') throw new Error('The editor could not convert this content.');
            input.value = value;
            input.dispatchEvent(new Event('input', {bubbles: true}));
            visualDirty = false;
        }

        function comparableSource(value) {
            return value.replace(/\r\n/g, '\n').replace(/^(?:[ \t]*\n)+/, '').replace(/(?:\n[ \t]*)+$/, '');
        }

        function show(modeName) {
            mode = modeName;
            input.hidden = mode !== 'source';
            output.hidden = mode !== 'preview';
            toolbar.hidden = mode !== 'source';
            if (visual) visual.container.$.hidden = mode !== 'visual';
            write.setAttribute('aria-pressed', String(mode === 'source'));
            preview.setAttribute('aria-pressed', String(mode === 'preview'));
            const visualButton = views.querySelector('[data-editor-visual]');
            if (visualButton) visualButton.setAttribute('aria-pressed', String(mode === 'visual'));
            const unlock = views.querySelector('[data-editor-unlock]');
            if (unlock) unlock.hidden = mode !== 'visual' || !visualLocked;
        }

        async function renderSource(formatName) {
            const params = new URLSearchParams({
                do: 'elog_preview', sectok: form.querySelector('[name=sectok]').value,
                editor_scope: editor.dataset.editorScope, log_content: input.value
            });
            if (formatName) params.set('editor_format', formatName);
            const response = await fetch(form.action, {method: 'POST', body: params});
            if (!response.ok) throw new Error('HTTP ' + response.status);
            return response.text();
        }

        write.addEventListener('click', function () {
            userInteracted = true;
            try { syncVisual(); } catch (error) { status.textContent = 'Could not convert editor content: ' + error.message; return; }
            request++;
            show('source');
            status.textContent = '';
            input.focus();
        });
        preview.addEventListener('click', async function () {
            userInteracted = true;
            try { syncVisual(); } catch (error) { status.textContent = 'Could not convert editor content: ' + error.message; return; }
            const current = ++request;
            show('preview');
            output.replaceChildren();
            status.textContent = 'Loading preview…';
            try {
                const html = await renderSource('');
                if (current !== request) return;
                output.innerHTML = html;
                status.textContent = 'Preview updated.';
            } catch (error) {
                if (current === request) status.textContent = 'Could not load preview: ' + error.message;
            }
        });
        form.addEventListener('submit', function (event) {
            try { syncVisual(); } catch (error) {
                event.preventDefault();
                event.stopImmediatePropagation();
                status.textContent = 'Could not convert editor content: ' + error.message;
            }
        }, true);

        if (editor.dataset.ckgeditEnabled !== '1') return;
        (async function () {
            const base = editor.dataset.ckgeditBase;
            let field = null;
            try {
                if (!window.CKEDITOR) await loadScript(document, base + 'ckeditor/ckeditor.js');
                convert = await createConverter(base);
                if (!window.CKEDITOR || !convert) throw new Error('Editor resources unavailable.');
                field = document.createElement('textarea');
                field.id = 'elog-visual-editor';
                field.setAttribute('aria-label', input.labels[0] ? input.labels[0].textContent : 'Content');
                editor.insertBefore(field, output);
                visual = CKEDITOR.replace(field, {
                    customConfig: '', allowedContent: true, height: 280,
                    title: (input.labels[0] ? input.labels[0].textContent : 'Content') + ' visual editor',
                    toolbar: [
                        {name: 'basicstyles', items: ['Bold', 'Italic', 'Underline', 'Strike', 'RemoveFormat']},
                        {name: 'paragraph', items: ['NumberedList', 'BulletedList', 'Outdent', 'Indent', 'Blockquote']},
                        {name: 'links', items: ['Link', 'Unlink']},
                        {name: 'styles', items: ['Format']},
                        {name: 'clipboard', items: ['Undo', 'Redo']}
                    ]
                });
                await new Promise(function (resolve, reject) {
                    const timer = setTimeout(function () { reject(new Error('Editor startup timed out.')); }, 10000);
                    visual.once('instanceReady', function () { clearTimeout(timer); resolve(); });
                    visual.once('error', function () { clearTimeout(timer); reject(new Error('Could not start editor.')); });
                });
                visual.container.$.hidden = true;
                visual.on('change', function () {
                    if (!settingData && !visualLocked) {
                        visualDirty = true;
                        input.dispatchEvent(new Event('input', {bubbles: true}));
                    }
                });
                const visualButton = document.createElement('button');
                visualButton.type = 'button';
                visualButton.dataset.editorVisual = '';
                visualButton.textContent = 'Visual';
                visualButton.setAttribute('aria-pressed', 'false');
                views.insertBefore(visualButton, write);
                write.textContent = 'Source';
                const unlock = document.createElement('button');
                unlock.type = 'button';
                unlock.dataset.editorUnlock = '';
                unlock.textContent = 'Edit visual version';
                unlock.hidden = true;
                views.appendChild(unlock);
                unlock.addEventListener('click', function () {
                    if (!confirm('Visual editing will convert the source to DokuWiki syntax. Continue?')) return;
                    visualLocked = false;
                    visual.setReadOnly(false);
                    unlock.hidden = true;
                    status.textContent = 'Visual editing enabled. The source will be converted when edited.';
                });
                visualButton.addEventListener('click', async function () {
                    userInteracted = true;
                    if (mode === 'visual') return;
                    const current = ++request;
                    status.textContent = 'Loading visual editor…';
                    try {
                        const html = await renderSource('ckgedit');
                        if (current !== request) return;
                        settingData = true;
                        await new Promise(function (resolve, reject) {
                            const timer = setTimeout(function () { reject(new Error('Editor content loading timed out.')); }, 10000);
                            visual.setData(html, function () { clearTimeout(timer); resolve(); });
                        });
                        settingData = false;
                        if (current !== request) return;
                        visualDirty = false;
                        visualLocked = input.value !== '' && comparableSource(convert(visual.getData())) !== comparableSource(input.value);
                        visual.setReadOnly(visualLocked);
                        show('visual');
                        status.textContent = visualLocked
                            ? 'The original source may change during visual editing. Use Source to keep editing it, or enable visual editing.'
                            : '';
                    } catch (error) {
                        settingData = false;
                        if (current !== request) return;
                        show('source');
                        status.textContent = 'Visual editor unavailable: ' + error.message;
                    }
                });
                if (!sourceEdited && !userInteracted && document.activeElement !== input) visualButton.click();
            } catch (error) {
                if (visual) {
                    try { visual.destroy(true); } catch (_) {}
                }
                if (field) field.remove();
                visual = null;
                show('source');
                status.textContent = 'Visual editor unavailable. Continue in Source mode.';
            }
        }());
    });
}());
