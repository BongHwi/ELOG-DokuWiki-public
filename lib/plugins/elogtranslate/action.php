<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;

class action_plugin_elogtranslate extends ActionPlugin
{
    public function register(EventHandler $controller): void
    {
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'handleUserTranslate');
    }

    public function handleUserTranslate(Event $event): void
    {
        global $ID, $INPUT;

        if ($INPUT->server->str('REQUEST_METHOD') !== 'POST') return;
        $action = $INPUT->post->str('elog_translate_action');
        if (!in_array($action, ['translate', 'admin_retranslate', 'fetch_view'], true)) return;

        $isAjax = $INPUT->post->bool('elog_ajax');
        $entry = cleanID($INPUT->post->str('entry', (string)$ID));
        $language = $INPUT->post->str('language');
        $target = $entry !== '' ? $entry : (string)$ID;
        $redirectQuery = ($language === 'original' || isset(helper_plugin_elogtranslate::LANGUAGES[$language]))
            ? ['elog_lang' => $language]
            : [];

        $plugin = plugin_load('helper', 'elogtranslate');
        if (!$plugin) return;

        if ($action === 'fetch_view') {
            if ($language !== 'original' && !isset(helper_plugin_elogtranslate::LANGUAGES[$language])) {
                $this->respond(true, false, 'Unsupported language.', $target, [], 400);
                return;
            }
            setcookie('elog_lang', $language, [
                'expires' => time() + 31536000,
                'path' => DOKU_BASE,
                'secure' => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            require_once DOKU_INC . 'lib/tpl/elog/translation_reader.php';
            $locale = $language !== 'original'
                ? $language
                : (elog_translation_browser_language($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '') ?? 'en');
            $copy = elog_translation_reader_copy($locale);

            if ($language === 'original') {
                $orig = $plugin->readOriginal($entry);
                if (!$orig) {
                    $this->respond(true, false, 'Entry is unavailable.', $target, [], 404);
                    return;
                }
                $this->respond(true, true, '', $target, $redirectQuery, 200, [
                    'status' => 'original', 'language' => 'original', 'locale' => $locale,
                    'title' => $orig['title'], 'html' => $orig['html'], 'copy' => $copy,
                ]);
                return;
            }

            $res = $plugin->read($entry, $language);
            $status = $res['status'] ?? 'unavailable';
            if ($status === 'ready') {
                $this->respond(true, true, '', $target, $redirectQuery, 200, [
                    'status' => 'ready', 'language' => $language, 'locale' => $locale,
                    'title' => $res['title'], 'html' => $res['html'],
                    'profile' => $res['profile'] ?? '', 'model' => $res['model'] ?? '',
                    'copy' => $copy,
                ]);
                return;
            }

            $orig = $plugin->readOriginal($entry);
            $canReq = $plugin->canRequestTranslation($entry);
            $shouldAuto = $canReq && in_array($status, ['missing', 'stale'], true) && $plugin->shouldAutoTranslate($entry, $language);
            $this->respond(true, true, '', $target, $redirectQuery, 200, [
                'status' => $status, 'language' => $language, 'locale' => $locale,
                'title' => $orig['title'] ?? '', 'html' => $orig['html'] ?? '',
                'notice' => $copy[$status] ?? $copy['unavailable'],
                'can_request' => $canReq && in_array($status, ['missing', 'stale'], true),
                'should_auto' => $shouldAuto,
                'source_hash' => $canReq ? ($plugin->sourceHash($entry) ?? '') : '',
                'request_key' => $canReq ? bin2hex(random_bytes(16)) : '',
                'sectok' => $canReq ? getSecurityToken() : '',
                'copy' => $copy,
            ]);
            return;
        }

        $actor = $INPUT->server->str('REMOTE_USER');
        if ($actor === '') {
            $this->respond($isAjax, false, 'Sign in to request a translation.', $target, $redirectQuery, 403);
            return;
        }
        if (!checkSecurityToken($INPUT->post->str('sectok'))) {
            $this->respond($isAjax, false, 'Invalid security token. Please try again.', $target, $redirectQuery, 403);
            return;
        }

        if ($action === 'admin_retranslate') {
            if (!auth_isadmin()) {
                $this->respond($isAjax, false, 'Only administrators can regenerate translations with a specific model.', $target, $redirectQuery, 403);
                return;
            }
            try {
                $notice = $plugin->generate(
                    $entry,
                    $language,
                    $INPUT->post->str('profile'),
                    $INPUT->post->str('request_key'),
                    $INPUT->post->str('source_hash'),
                    $actor,
                    true
                );
                setcookie('elog_lang', $language, [
                    'expires' => time() + 31536000,
                    'path' => DOKU_BASE,
                    'secure' => is_ssl(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
                $payload = ['status' => 'published', 'language' => $language];
                if ($isAjax) {
                    $rendered = $plugin->read($entry, $language);
                    if (($rendered['status'] ?? '') === 'ready') {
                        $payload['title'] = $rendered['title'];
                        $payload['html'] = $rendered['html'];
                        $payload['profile'] = $rendered['profile'] ?? '';
                        $payload['model'] = $rendered['model'] ?? '';
                    }
                }
                $this->respond($isAjax, true, $notice, $target, $redirectQuery, 200, $payload);
            } catch (ElogTranslationProblem $problem) {
                $this->respond($isAjax, false, $problem->getMessage(), $target, $redirectQuery, 400);
            } catch (Throwable $error) {
                $this->respond($isAjax, false, 'The translation request could not be completed.', $target, $redirectQuery, 500);
            }
            return;
        }

        try {
            if ($isAjax && $INPUT->post->has('chunk_index')) {
                $chunkIndex = $INPUT->post->int('chunk_index', 0);
                $res = $plugin->translateChunkForUser(
                    $entry,
                    $language,
                    $INPUT->post->str('request_key'),
                    $INPUT->post->str('source_hash'),
                    $actor,
                    $chunkIndex
                );
                $this->respond(true, true, '', $target, $redirectQuery, 200, $res + ['language' => $language]);
                return;
            }

            $result = $plugin->translateForUser(
                $entry,
                $language,
                $INPUT->post->str('request_key'),
                $INPUT->post->str('source_hash'),
                $actor
            );
            $status = $result['status'] ?? 'ready';
            if (!$isAjax && ($status === 'published' || $status === 'ready')) {
                setcookie('elog_lang', $language, [
                    'expires' => time() + 31536000,
                    'path' => DOKU_BASE,
                    'secure' => is_ssl(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
            $notice = $status === 'published'
                ? (!empty($result['used_fallback']) ? 'Translation generated using the fallback service.' : 'Translation generated.')
                : 'Translation ready.';
            $payload = ['status' => $status, 'language' => $language];
            if ($isAjax && ($status === 'published' || $status === 'ready')) {
                $rendered = $plugin->read($entry, $language);
                if (($rendered['status'] ?? '') === 'ready') {
                    $payload['title'] = $rendered['title'];
                    $payload['html'] = $rendered['html'];
                    $payload['profile'] = $rendered['profile'] ?? '';
                    $payload['model'] = $rendered['model'] ?? '';
                }
            }
            $this->respond($isAjax, true, $notice, $target, $redirectQuery, 200, $payload);
        } catch (ElogTranslationProblem $problem) {
            $this->respond($isAjax, false, $problem->getMessage(), $target, $redirectQuery, $problem->httpStatus);
        } catch (Throwable $error) {
            $this->respond($isAjax, false, 'The translation request could not be completed.', $target, $redirectQuery, 500);
        }
    }

    private function respond(
        bool $isAjax, bool $ok, string $message, string $target, array $redirectQuery, int $httpStatus, array $extra = []
    ): void {
        if ($isAjax) {
            http_response_code($ok ? 200 : $httpStatus);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['ok' => $ok, 'message' => $message] + $extra, JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($message !== '') msg($message, $ok ? 1 : -1);
        send_redirect(wl($target, $redirectQuery, true, '&'));
    }
}
