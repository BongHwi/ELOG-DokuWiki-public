// Optional browser integration against the disposable wiki created by run-e2e.sh.
import {spawn} from 'node:child_process';
import {copyFileSync, mkdtempSync, rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join, resolve} from 'node:path';

const {ELOG_BROWSER: browser, ELOG_TEST_BASE: base, ELOG_TEST_PASSWORD: password} = process.env;
if (!browser || !base || !password || new URL(base).hostname !== '127.0.0.1') {
    console.error('[FAIL] Browser test needs a browser, disposable local URL and password');
    process.exit(1);
}
const origin = new URL(base).origin;
const profile = mkdtempSync(join(tmpdir(), 'elog-browser-'));
const fixture = join(profile, 'demo,canvas.root');
copyFileSync(resolve('data/media/demo/3_0_0_qa_hist_example.root'), fixture);
const chrome = spawn(browser, [
    '--headless', '--disable-extensions', '--no-first-run', '--disable-background-networking',
    '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost', '--remote-debugging-pipe',
    '--user-data-dir=' + profile, 'about:blank'
], {stdio: ['ignore', 'ignore', 'ignore', 'pipe', 'pipe']});
let seq = 0, rest = '', session, passes = 0;
const pending = new Map(), errors = [], externalResponses = [];
chrome.stdio[4].on('data', chunk => {
    rest += chunk;
    let end;
    while ((end = rest.indexOf('\0')) !== -1) {
        const message = JSON.parse(rest.slice(0, end));
        rest = rest.slice(end + 1);
        if (pending.has(message.id)) {
            const {resolve: done, reject} = pending.get(message.id);
            pending.delete(message.id);
            message.error ? reject(new Error(JSON.stringify(message.error))) : done(message.result);
        } else if (message.method === 'Fetch.requestPaused') {
            const url = message.params.request.url;
            let local = false;
            try { local = new URL(url).origin === origin; } catch {}
            call(local ? 'Fetch.continueRequest' : 'Fetch.failRequest',
                local ? {requestId: message.params.requestId} : {requestId: message.params.requestId, errorReason: 'BlockedByClient'},
                message.sessionId).catch(e => errors.push(String(e)));
        } else if (message.method === 'Network.responseReceived') {
            const url = message.params.response.url;
            if (/^https?:/i.test(url) && new URL(url).origin !== origin) externalResponses.push(url);
        } else if (message.method === 'Runtime.exceptionThrown') {
            errors.push(message.params.exceptionDetails.exception?.description ?? message.params.exceptionDetails.text);
        }
    }
});
chrome.on('error', e => {
    for (const {reject} of pending.values()) reject(e);
    pending.clear();
});
function call(method, params = {}, sid = session) {
    return new Promise((resolve, reject) => {
        const id = ++seq;
        pending.set(id, {resolve, reject});
        chrome.stdio[3].write(JSON.stringify({id, method, params, sessionId: sid}) + '\0', e => {
            if (e) { pending.delete(id); reject(e); }
        });
    });
}
async function navigate(url) {
    const result = await call('Page.navigate', {url});
    if (result.errorText) throw new Error('Local wiki navigation failed: ' + result.errorText);
}
async function evaluate(expression) {
    const result = await call('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true});
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description ?? result.exceptionDetails.text);
    return result.result.value;
}
async function until(expression, timeout = 30000) {
    const deadline = Date.now() + timeout;
    do {
        if (chrome.exitCode !== null || chrome.signalCode !== null) throw new Error('Browser exited unexpectedly');
        try { if (await evaluate(expression)) return; } catch (error) {
            if (chrome.exitCode !== null || chrome.signalCode !== null) throw error;
        }
        await new Promise(done => setTimeout(done, 200));
    } while (Date.now() < deadline);
    throw new Error('Timed out waiting for ' + expression);
}
async function viewFirstPlot() {
    await until('!!document.querySelector("[data-elog-root-url]")');
    await evaluate('document.querySelector("[data-elog-root-url]").scrollIntoView({block:"center"}); true');
    await until('!!document.querySelector("[data-elog-root-url] svg")', 90000);
}
function check(label, condition) {
    if (!condition) throw new Error(label);
    passes++;
    console.log('[PASS] ' + label);
}
const timer = setTimeout(() => {
    chrome.kill();
    for (const {reject} of pending.values()) reject(new Error('Browser workflow timed out'));
    pending.clear();
}, 180000);
try {
    const {targetId} = await call('Target.createTarget', {url: 'about:blank'});
    session = (await call('Target.attachToTarget', {targetId, flatten: true})).sessionId;
    await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
    await call('Fetch.enable', {patterns: [{urlPattern: 'http://*'}, {urlPattern: 'https://*'}]});
    await navigate(base + '?id=demo:start&do=rootplots');
    await viewFirstPlot();
    check('Offline gallery draws the demo ROOT canvas as SVG', true);

    await navigate(base + '?id=start&do=login');
    await until('!!document.querySelector("input[name=u]")');
    await evaluate(`document.querySelector('input[name=u]').value='e2e_member';document.querySelector('input[name=p]').value=${JSON.stringify(password)};document.querySelector('input[name=u]').form.requestSubmit();true`);
    await until('document.body.innerText.includes("E2E Member")');
    await navigate(base + '?id=demo:start&do=newlog');
    await until('document.readyState === "complete" && !!document.querySelector("#root_file_input")');
    check('Source editor exposes its toolbar', await evaluate(`!document.querySelector('.elog-editor-controls').hidden`));
    check('Formatting preserves selection and changes only the selected source', await evaluate(`(() => { const input=document.querySelector('#wiki__text'); input.value='before words after'; input.setSelectionRange(7,12); document.querySelector('[data-editor-format=bold]').click(); return input.value==='before **words** after' && input.selectionStart===9 && input.selectionEnd===14; })()`));
    await evaluate(`document.querySelector('[data-editor-preview]').click(); true`);
    await until(`document.querySelector('[data-editor-output] strong')?.textContent === 'words'`);
    check('Preview uses the server renderer', true);
    check('Preview retains the original source', await evaluate(`document.querySelector('#wiki__text').value === 'before **words** after'`));
    check('Write returns focus to source', await evaluate(`(() => { document.querySelector('[data-editor-write]').click(); return document.activeElement === document.querySelector('#wiki__text') && !document.querySelector('#wiki__text').hidden; })()`));
    const {result: fileInput} = await call('Runtime.evaluate', {expression: 'document.querySelector("#root_file_input")'});
    await call('DOM.setFileInputFiles', {objectId: fileInput.objectId, files: [fixture]});
    await until(`Array.from(document.querySelectorAll('#root_tree_view div')).some(el => /canvas_test.*TCanvas/.test(el.textContent))`, 90000);
    check('Composer browses comma-named demo ROOT file', true);
    check('Composer selects the canvas_test object', await evaluate(`(() => {const el=Array.from(document.querySelectorAll('#root_tree_view div')).find(e => /canvas_test.*TCanvas/.test(e.textContent)); if(!el)return false; el.click(); return document.querySelector('#root_plots_hidden').value.includes('canvas_test');})()`));
    await evaluate(`document.querySelector('#log_subject').value='Offline ROOT browser workflow';document.querySelector('#wiki__text').value='Offline canvas fixture';document.querySelector('#log_form').requestSubmit();true`);
    await until(`!document.querySelector('#log_form') && document.body.innerText.includes('Offline canvas fixture')`, 30000);
    await viewFirstPlot();
    check('Saved entry draws the selected canvas offline', true);
    const priorLoad = await evaluate('performance.timeOrigin');
    await call('Page.reload');
    await until(`performance.timeOrigin !== ${priorLoad} && document.readyState === "complete"`);
    await viewFirstPlot();
    check('Reload retains and draws the selected canvas', true);
    check('No external HTTP response succeeded', externalResponses.length === 0);
    check('No uncaught browser JavaScript errors', errors.length === 0);
} catch (error) {
    console.error('[FAIL] Offline ROOT browser workflow:', error.message);
    if (errors.length) console.error('Browser errors:', errors.join('\n'));
    process.exitCode = 1;
} finally {
    clearTimeout(timer);
    console.log(`Browser checks: ${passes} passed; ${process.exitCode ? 1 : 0} failed`);
    chrome.kill();
    await new Promise(done => { if (chrome.exitCode !== null || chrome.signalCode !== null) done(); else { chrome.once('exit', done); setTimeout(done, 2000); } });
    rmSync(profile, {recursive: true, force: true});
}
