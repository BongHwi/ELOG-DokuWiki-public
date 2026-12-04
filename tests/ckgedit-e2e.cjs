#!/usr/bin/env node
// Optional browser test for a disposable loopback wiki with a ckgtest fixture.
// ELOG_PLAYWRIGHT_CORE points to an installed playwright-core package.
// ELOG_TEST_BASE is the local doku.php URL and ELOG_TEST_PASSWORD_FILE holds the
// shared fixture password. ELOG_TEST_ADMIN, ELOG_TEST_MEMBER and ELOG_TEST_MANAGER
// select fixture users. Set ELOG_EXPECT_CKG=0 for the plugin-free source fallback.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const {ELOG_PLAYWRIGHT_CORE, ELOG_TEST_BASE, ELOG_TEST_PASSWORD_FILE} = process.env;
if (!ELOG_PLAYWRIGHT_CORE || !ELOG_TEST_BASE || !ELOG_TEST_PASSWORD_FILE ||
    !['127.0.0.1', 'localhost', '::1'].includes(new URL(ELOG_TEST_BASE).hostname)) {
    throw new Error('Set ELOG_PLAYWRIGHT_CORE, a loopback ELOG_TEST_BASE and ELOG_TEST_PASSWORD_FILE');
}
const {chromium} = require(ELOG_PLAYWRIGHT_CORE);
const password = fs.readFileSync(ELOG_TEST_PASSWORD_FILE, 'utf8').trim();
const accounts = {
    admin: process.env.ELOG_TEST_ADMIN || 'ckgadmin',
    member: process.env.ELOG_TEST_MEMBER || 'ckgmember',
    manager: process.env.ELOG_TEST_MANAGER || 'ckgmanager',
};
const expectVisual = process.env.ELOG_EXPECT_CKG !== '0';
const output = process.env.ELOG_TEST_ARTIFACT_DIR || 'work/visualizations/ckgedit';
fs.mkdirSync(output, {recursive: true});
let passed = 0;
function check(label, condition) {
    assert.ok(condition, label);
    console.log('[PASS]', label);
    passed++;
}
async function login(page, user) {
    await page.context().clearCookies();
    await page.goto(`${ELOG_TEST_BASE}?id=start&do=login`);
    await page.locator('input[name=u]').fill(user);
    await page.locator('input[name=p]').fill(password);
    await Promise.all([
        page.waitForLoadState('domcontentloaded'),
        page.locator('button[type=submit],input[type=submit]').first().click(),
    ]);
}
async function openEditor(page, query) {
    await page.goto(`${ELOG_TEST_BASE}?${query}`, {waitUntil: 'networkidle'});
    await page.locator('[data-elog-editor]').waitFor();
    if (expectVisual) {
        await page.waitForFunction(() => window.CKEDITOR && Object.values(window.CKEDITOR.instances).some(i => i.status === 'ready'), null, {timeout: 30000});
    }
}
async function capture(page, name) {
    await page.screenshot({path: path.join(output, name + '.png'), fullPage: true});
}
async function setVisualHtml(page, html) {
    await page.evaluate(html => new Promise(resolve => {
        const instance = Object.values(window.CKEDITOR.instances)[0];
        instance.setData(html, () => { instance.fire('change'); resolve(); });
    }), html);
}
async function rawPage(page, id) {
    const result = await page.request.get(`${ELOG_TEST_BASE}?id=${encodeURIComponent(id)}&do=export_raw`);
    assert.equal(result.status(), 200, 'read saved source');
    return result.text();
}

(async () => {
    const browser = await chromium.launch({channel: process.env.ELOG_BROWSER_CHANNEL || 'chrome', headless: true});
    try {
        for (const width of [390, 1372]) {
            const context = await browser.newContext({viewport: {width, height: 900}});
            const page = await context.newPage();
            const failures = [];
            page.on('pageerror', error => failures.push(error.message));
            await login(page, accounts.member);
            await openEditor(page, 'id=ckgtest:start&do=newlog');
            const editor = page.locator('[data-elog-editor]');
            check(`${width}px new entry exposes the expected editor mode`,
                (await editor.getAttribute('data-ckgedit-enabled')) === (expectVisual ? '1' : null));
            check(`${width}px editor fits the viewport`, await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            await capture(page, `new-${width}`);
            if (!expectVisual) {
                check(`${width}px source textarea is usable without CKGEdit`, await editor.locator('textarea').isVisible());
                await page.locator('#log_subject').fill(`Source fallback ${width}`);
                await page.locator('#wiki__text').fill('Source **bold** example');
                await page.locator('[data-editor-preview]').click();
                check(`${width}px source preview renders formatting`, await page.locator('[data-editor-output] strong').textContent() === 'bold');
                await Promise.all([
                    page.waitForURL(/id=ckgtest(?:%3A|:)\d+/i),
                    page.locator('#log_form button[type=submit]').last().click(),
                ]);
                const id = new URL(page.url()).searchParams.get('id');
                check(`${width}px source content saves without the plugin`, (await rawPage(page, id)).includes('Source **bold** example'));
                await context.close();
                continue;
            }
            await openEditor(page, 'id=ckgtest:1&do=reply');
            check(`${width}px reply opens the visual editor`, await page.locator('.cke_wysiwyg_frame').isVisible());
            await capture(page, `reply-${width}`);
            await login(page, accounts.admin);
            await openEditor(page, 'id=ckgtest:1&do=edit');
            check(`${width}px administrator edit opens the visual editor`, await page.locator('.cke_wysiwyg_frame').isVisible());
            await capture(page, `edit-${width}`);
            await login(page, accounts.manager);
            await openEditor(page, 'id=ckgtest:start&do=elog_book_info_edit');
            check(`${width}px book information opens the visual editor`, await page.locator('.cke_wysiwyg_frame').isVisible());
            await capture(page, `book-${width}`);
            check(`${width}px page has no uncaught JavaScript errors`, failures.length === 0);
            await context.close();
        }
        if (expectVisual) {
            const fallbackContext = await browser.newContext({viewport: {width: 390, height: 900}});
            const fallbackPage = await fallbackContext.newPage();
            await fallbackPage.route('**/lib/plugins/ckgedit/ckeditor/ckeditor.js', route => route.abort());
            await login(fallbackPage, accounts.admin);
            await fallbackPage.goto(`${ELOG_TEST_BASE}?id=ckgtest:1&do=edit`, {waitUntil: 'networkidle'});
            await fallbackPage.locator('[data-editor-status]').getByText(/unavailable/i).waitFor();
            check('Resource failure falls back to editable original source',
                await fallbackPage.locator('[data-elog-editor] textarea').isVisible() &&
                (await fallbackPage.locator('[data-elog-editor] textarea').inputValue()).includes('**wiki syntax**'));
            await capture(fallbackPage, 'source-fallback');
            await fallbackContext.close();
            const context = await browser.newContext({viewport: {width: 1372, height: 900}});
            const page = await context.newPage();
            await login(page, accounts.member);
            await openEditor(page, 'id=ckgtest:start&do=newlog');
            await page.locator('#log_subject').fill('CKEditor workflow');
            const body = page.frameLocator('.cke_wysiwyg_frame').locator('body');
            await body.click();
            await page.locator('.cke_button__bold').click();
            await page.keyboard.type('Toolbar bold');
            check('Bold toolbar formats entered text', await page.evaluate(() => Object.values(CKEDITOR.instances)[0].getData().includes('<strong>Toolbar bold</strong>')));
            await page.locator('#log_images').setInputFiles(path.resolve('data/media/demo/2_cat.jpg'));
            await page.locator('#root_file_input').setInputFiles(path.resolve('data/media/demo/3_0_0_qa_hist_example.root'));
            const canvas = page.locator('#root_tree_view div').filter({hasText: /canvas_test.*TCanvas/}).last();
            await canvas.waitFor({timeout: 90000});
            await canvas.click();
            check('ROOT canvas can be selected alongside visual editing', (await page.locator('#root_plots_hidden').inputValue()).includes('canvas_test'));
            await setVisualHtml(page, '<p><strong>Bold example</strong></p><ul><li>First item</li><li>Second item</li></ul><p><a href="https://example.org/fixture">Example link</a></p>');
            await page.locator('[data-editor-preview]').click();
            await page.locator('[data-editor-output] strong').waitFor();
            check('Preview renders visual bold, list and link',
                await page.locator('[data-editor-output] li').count() === 2 &&
                await page.locator('[data-editor-output] a').count() > 0);
            await capture(page, 'preview');
            await page.locator('#log_form button[type=submit]').last().click();
            await page.waitForURL(/id=ckgtest(?:%3A|:)\d+/i);
            const id = new URL(page.url()).searchParams.get('id');
            const raw = await rawPage(page, id);
            check('Visual content saves as DokuWiki source', raw.includes('**Bold example**') && raw.includes('First item') && raw.includes('[[https://example.org/fixture'));
            check('ROOT selection survives saving', raw.includes('canvas_test'));
            check('Image attachment survives saving', await page.locator('.entry-material img').count() > 0);
            await openEditor(page, `id=${encodeURIComponent(id)}&do=reply`);
            await setVisualHtml(page, '<p><strong>Reply format</strong></p>');
            await page.locator('#log_form button[type=submit]').last().click();
            await page.waitForURL(/id=ckgtest(?:%3A|:)\d+/i);
            const reply = new URL(page.url()).searchParams.get('id');
            check('Visual reply saves formatted source', (await rawPage(page, reply)).includes('**Reply format**'));
            await login(page, accounts.admin);
            await openEditor(page, `id=${encodeURIComponent(id)}&do=edit`);
            const before = await rawPage(page, id);
            await page.locator('#log_form button[type=submit]').last().click();
            await page.waitForURL(/id=ckgtest(?:%3A|:)\d+/i);
            check('Unchanged source survives visual editor', (await rawPage(page, id)) === before);

            await openEditor(page, 'id=ckgtest:start&do=newlog');
            await page.locator('#log_subject').fill('Mixed source workflow');
            await page.locator('[data-editor-write]').click();
            const mixed = 'Wiki **bold** content\n\n<markdown>\n# Markdown heading\n\n- alpha\n- beta\n</markdown>\n';
            await page.locator('#wiki__text').pressSequentially(mixed);
            await Promise.all([
                page.waitForURL(/id=ckgtest(?:%3A|:)\d+/i),
                page.locator('#log_form button[type=submit]').last().click(),
            ]);
            const mixedId = new URL(page.url()).searchParams.get('id');
            const mixedBefore = await rawPage(page, mixedId);
            check('Keyboard-typed Wiki and Markdown save as source', mixedBefore.includes('Wiki **bold** content') && mixedBefore.includes('<markdown>') && mixedBefore.includes('# Markdown heading'));
            await openEditor(page, `id=${encodeURIComponent(mixedId)}&do=edit`);
            await page.locator('#log_form button[type=submit]').last().click();
            await page.waitForURL(/id=ckgtest(?:%3A|:)\d+/i);
            check('Mixed Wiki and Markdown source survives an unchanged edit', (await rawPage(page, mixedId)) === mixedBefore);
            await openEditor(page, `id=${encodeURIComponent(mixedId)}&do=edit`);
            await page.locator('#log_subject').fill('Mixed source metadata change');
            await page.locator('#log_form button[type=submit]').last().click();
            await page.waitForURL(/id=ckgtest(?:%3A|:)\d+/i);
            const mixedAfter = await rawPage(page, mixedId);
            check('Changing only the subject preserves the source body',
                mixedAfter.includes('====== Mixed source metadata change ======') &&
                mixedAfter.split('====== Mixed source metadata change ======')[1] === mixedBefore.split('====== Mixed source workflow ======')[1]);

            await login(page, accounts.manager);
            await openEditor(page, 'id=ckgtest:start&do=elog_book_info_edit');
            const unlock = page.locator('[data-editor-unlock]');
            if (await unlock.isVisible()) {
                page.once('dialog', dialog => dialog.accept());
                await unlock.click();
            }
            await setVisualHtml(page, '<p><strong>Updated fixture introduction</strong></p>');
            await page.locator('button[type=submit]').last().click();
            await page.waitForURL(/id=ckgtest(?:%3A|:)start/i);
            check('Visual book information is saved as DokuWiki source', (await rawPage(page, 'ckgtest:start')).includes('**Updated fixture introduction**'));
            const bookBefore = await rawPage(page, 'ckgtest:start');
            await openEditor(page, 'id=ckgtest:start&do=elog_book_info_edit');
            await page.locator('button[type=submit]').last().click();
            await page.waitForURL(/id=ckgtest(?:%3A|:)start/i);
            check('Unchanged book information retains its original source', (await rawPage(page, 'ckgtest:start')) === bookBefore);
            await context.close();
        }
    } finally {
        await browser.close();
    }
    console.log(`CKGEdit browser checks: ${passed} passed`);
})().catch(error => { console.error('[FAIL]', error); process.exitCode = 1; });
