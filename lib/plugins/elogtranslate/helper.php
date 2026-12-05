<?php

use dokuwiki\Extension\Plugin;

require_once __DIR__ . '/document.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/openai.php';
require_once __DIR__ . '/google.php';

final class ElogTranslationProblem extends RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 400)
    {
        parent::__construct($message);
    }
}

class helper_plugin_elogtranslate extends Plugin
{
    public const LANGUAGES = ['ko' => '한국어', 'en' => 'English', 'ja' => '日本語'];
    public const DEFAULT_POLICY = [
        'allow_user_translate' => 1,
        'auto_translate' => 1,
        'user_hourly_limit' => 20,
        'user_daily_limit' => 60,
        'global_rpm_limit' => 10,
        'global_max_pending' => 2,
    ];
    public const DEFAULT_BATCH = [
        'batch_enabled' => 1,
        'batch_languages' => 'en,ja',
        'batch_profile' => '',
        'batch_max_entries' => 100,
    ];
    private ?ElogTranslationStore $store = null;
    private ?array $profiles = null;
    private ?array $profileConfig = null;
    private ?array $policy = null;

    public function canManage(string $id): bool
    {
        return auth_isadmin() && $this->canRead($id);
    }

    public function policy(): array
    {
        if ($this->policy !== null) return $this->policy;
        $stored = is_file($this->path()) ? $this->store()->getSettings() : [];
        $policy = self::DEFAULT_POLICY;
        foreach ($policy as $key => $default) {
            if (isset($stored[$key]) && is_numeric($stored[$key])) {
                $policy[$key] = max(0, (int)$stored[$key]);
            }
        }
        return $this->policy = $policy;
    }

    public function savePolicy(array $input): void
    {
        if (!auth_isadmin()) throw new ElogTranslationProblem('Only administrators can update translation policy.');
        $values = [
            'allow_user_translate' => !empty($input['allow_user_translate']) ? 1 : 0,
            'auto_translate' => !empty($input['auto_translate']) ? 1 : 0,
        ];
        $bounds = [
            'user_hourly_limit' => [0, 10000],
            'user_daily_limit' => [0, 100000],
            'global_rpm_limit' => [0, 1000],
            'global_max_pending' => [0, 50],
        ];
        foreach ($bounds as $key => [$min, $max]) {
            $raw = trim((string)($input[$key] ?? self::DEFAULT_POLICY[$key]));
            if (!ctype_digit($raw)) throw new ElogTranslationProblem('Rate limits must be non-negative integers.');
            $num = (int)$raw;
            if ($num < $min || $num > $max) throw new ElogTranslationProblem('Rate limit value is out of range.');
            $values[$key] = $num;
        }
        $this->store()->saveSettings($values);
        $this->policy = $values;
    }

    public function batchSettings(): array
    {
        $stored = is_file($this->path()) ? $this->store()->getSettings() : [];
        $langs = array_values(array_filter(
            explode(',', (string)($stored['batch_languages'] ?? self::DEFAULT_BATCH['batch_languages'])),
            static fn ($l) => isset(self::LANGUAGES[$l])
        ));
        $lastRun = null;
        if (!empty($stored['batch_last_run'])) {
            $decoded = json_decode($stored['batch_last_run'], true);
            if (is_array($decoded)) $lastRun = $decoded;
        }
        return [
            'enabled' => isset($stored['batch_enabled']) ? (int)$stored['batch_enabled'] === 1 : true,
            'languages' => $langs,
            'profile' => (string)($stored['batch_profile'] ?? ''),
            'max_entries' => max(1, min(1000, (int)($stored['batch_max_entries'] ?? self::DEFAULT_BATCH['batch_max_entries']))),
            'last_run' => $lastRun,
        ];
    }

    public function saveBatchSettings(array $input): void
    {
        if (!auth_isadmin()) throw new ElogTranslationProblem('Only administrators can update scheduled translation settings.');
        $langs = array_values(array_unique(array_filter(
            (array)($input['batch_languages'] ?? []),
            static fn ($l) => is_string($l) && isset(self::LANGUAGES[$l])
        )));
        $profile = trim((string)($input['batch_profile'] ?? ''));
        if ($profile !== '' && !isset($this->configuredProfiles()[$profile])) {
            throw new ElogTranslationProblem('Select a valid translation profile for scheduled pre-translation.');
        }
        $rawMax = trim((string)($input['batch_max_entries'] ?? self::DEFAULT_BATCH['batch_max_entries']));
        if (!ctype_digit($rawMax) || (int)$rawMax < 1 || (int)$rawMax > 1000) {
            throw new ElogTranslationProblem('Max entries per run must be between 1 and 1000.');
        }
        $this->store()->saveSettings([
            'batch_enabled' => !empty($input['batch_enabled']) ? 1 : 0,
            'batch_languages' => implode(',', $langs),
            'batch_profile' => $profile,
            'batch_max_entries' => (int)$rawMax,
        ]);
    }

    public function isBatchRunning(): bool
    {
        global $conf;
        $lockFile = rtrim((string)($conf['tmpdir'] ?? sys_get_temp_dir()), '/') . '/elogtranslate_batch.lock';
        if (!is_file($lockFile)) return false;
        $fp = @fopen($lockFile, 'c');
        if (!$fp) return false;
        $locked = !flock($fp, LOCK_EX | LOCK_NB);
        if (!$locked) flock($fp, LOCK_UN);
        fclose($fp);
        return $locked;
    }

    public function startBatchNow(): void
    {
        if (!auth_isadmin()) throw new ElogTranslationProblem('Only administrators can start batch pre-translation.');
        if ($this->isBatchRunning()) {
            throw new ElogTranslationProblem('A pre-translation batch is already running in the background.');
        }
        $cfg = $this->batchSettings();
        if (!$cfg['languages']) {
            throw new ElogTranslationProblem('Select at least one target language before running the batch.');
        }
        $cli = __DIR__ . '/cli.php';
        if (!is_file($cli)) throw new ElogTranslationProblem('Batch CLI runner is missing.');
        $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && stripos(basename(PHP_BINARY), 'php') === 0 && stripos(basename(PHP_BINARY), 'fpm') === false)
            ? PHP_BINARY
            : 'php';
        $cmd = escapeshellcmd($php) . ' ' . escapeshellarg($cli) . ' --force > /dev/null 2>&1 &';
        @exec($cmd);
    }

    /**
     * Idle-time batch pre-translation (CLI only).
     * Uses only the configured single profile (never paid fallbacks) and yields whenever a human user is active.
     */
    public function runBatchPretranslation(?callable $log = null, ?int $overrideLimit = null, bool $dryRun = false, bool $force = false): array
    {
        $cfg = $this->batchSettings();
        $summary = [
            'started_at' => gmdate('Y-m-d H:i:s'),
            'finished_at' => null,
            'profile' => null,
            'processed' => 0,
            'succeeded' => 0,
            'failed' => 0,
            'skipped' => 0,
            'yielded' => 0,
            'stopped_reason' => 'completed',
        ];
        if (!$force && !$cfg['enabled']) {
            $summary['stopped_reason'] = 'disabled';
            $summary['finished_at'] = gmdate('Y-m-d H:i:s');
            return $summary;
        }
        if (!$cfg['languages']) {
            $summary['stopped_reason'] = 'no_languages';
            $summary['finished_at'] = gmdate('Y-m-d H:i:s');
            return $summary;
        }

        $profiles = $this->configuredProfiles();
        $profileKey = $cfg['profile'];
        if ($profileKey === '') {
            foreach ($profiles as $key => $p) {
                if ($p['enabled'] && $p['role'] === 'primary') { $profileKey = $key; break; }
            }
        }
        $profile = ($profileKey !== '' && isset($profiles[$profileKey]) && $profiles[$profileKey]['enabled'])
            ? $profiles[$profileKey]
            : null;
        if ($profile === null) {
            $summary['stopped_reason'] = 'no_profile';
            $summary['finished_at'] = gmdate('Y-m-d H:i:s');
            return $summary;
        }
        $summary['profile'] = $profileKey;

        require_once DOKU_INC . 'lib/tpl/elog/elog_functions.php';
        $books = $this->batchLogbooks();
        $allowedBooks = $profile['books'];
        $maxEntries = $overrideLimit !== null ? max(1, $overrideLimit) : $cfg['max_entries'];
        $consecutiveFailures = 0;

        foreach ($books as $book) {
            if ($allowedBooks !== [] && !in_array($book, $allowedBooks, true)) continue;
            $entries = $this->batchEntries($book);

            foreach ($entries as $entryId) {
                if ($summary['processed'] >= $maxEntries) {
                    $summary['stopped_reason'] = 'limit_reached';
                    break 2;
                }
                if (!page_exists($entryId)) continue;

                try {
                    $source = $this->document($entryId);
                } catch (Throwable $e) {
                    continue;
                }
                $srcLang = $source->detectLanguage();

                foreach ($cfg['languages'] as $lang) {
                    if ($summary['processed'] >= $maxEntries) {
                        $summary['stopped_reason'] = 'limit_reached';
                        break 3;
                    }
                    if ($srcLang === $lang) {
                        $summary['skipped']++;
                        continue;
                    }
                    $existing = $this->store()->defaults($entryId, $lang, $source->hash);
                    if ($existing && $existing['source_hash'] === $source->hash && $existing['layout_hash'] === $source->layout()) {
                        $summary['skipped']++;
                        continue;
                    }

                    // Yield priority if a real user is currently translating or just requested one.
                    $waited = 0;
                    while (!$dryRun && $this->store()->hasRecentUserAttempt(30)) {
                        $summary['yielded']++;
                        if ($log) $log("Yielding to active user translation (wait #{$waited})...");
                        if ($waited >= 6) {
                            $summary['stopped_reason'] = 'yielded_to_user';
                            break 3;
                        }
                        sleep(10);
                        $waited++;
                    }

                    $summary['processed']++;
                    if ($dryRun) {
                        if ($log) $log("[dry-run] Would translate {$entryId} -> {$lang} via {$profileKey}");
                        continue;
                    }

                    $reqKey = bin2hex(random_bytes(16));
                    try {
                        if ($profile['type'] === 'openai' && $source->chunkCount() > 1) {
                            [$status, $attemptId, $message] = $this->executeChunkedAttempt(
                                $source, $entryId, $lang, $profileKey, $profile, $reqKey, $source->hash, 'scheduler'
                            );
                        } else {
                            [$status, $attemptId, $message] = $this->executeAttempt(
                                $source, $entryId, $lang, $profileKey, $profile, $reqKey, $source->hash, 'scheduler'
                            );
                        }
                        if ($status === 'success' && $attemptId !== null) {
                            $this->store()->publish($entryId, $source->hash, $lang, $attemptId, $source->layout());
                            $summary['succeeded']++;
                            $consecutiveFailures = 0;
                            if ($log) $log("[ok] {$entryId} -> {$lang} ({$profileKey})");
                        } else {
                            $summary['failed']++;
                            $consecutiveFailures++;
                            if ($log) $log("[fail] {$entryId} -> {$lang}: {$message}");
                        }
                    } catch (Throwable $e) {
                        $summary['failed']++;
                        $consecutiveFailures++;
                        if ($log) $log("[err] {$entryId} -> {$lang}: " . $e->getMessage());
                    }

                    if ($consecutiveFailures >= 3) {
                        $summary['stopped_reason'] = 'consecutive_failures';
                        break 3;
                    }
                }
            }
        }

        $summary['finished_at'] = gmdate('Y-m-d H:i:s');
        if (!$dryRun) {
            $this->store()->saveSettings(['batch_last_run' => json_encode($summary, JSON_UNESCAPED_UNICODE)]);
        }
        return $summary;
    }

    /** Scan all logbook directories (newest modified first) for CLI batch pre-translation. */
    private function batchLogbooks(): array
    {
        global $conf;
        $dir = (string)($conf['datadir'] ?? '');
        if ($dir === '' || !is_dir($dir)) return [];
        $books = [];
        foreach (scandir($dir) ?: [] as $file) {
            if ($file === '.' || $file === '..' || !is_dir($dir . '/' . $file)) continue;
            if (in_array($file, ['wiki', 'playground', 'help', 'archive'], true)) continue;
            $books[] = utf8_decodeFN($file);
        }
        usort($books, static fn ($a, $b) => filemtime($dir . '/' . utf8_encodeFN($b)) <=> filemtime($dir . '/' . utf8_encodeFN($a)));
        return $books;
    }

    /** Scan numbered entry IDs (newest first) for a logbook in CLI batch mode. */
    private function batchEntries(string $book): array
    {
        global $conf;
        $dir = rtrim((string)($conf['datadir'] ?? ''), '/') . '/' . utf8_encodeFN($book);
        if (!is_dir($dir)) return [];
        $entries = [];
        foreach (scandir($dir) ?: [] as $file) {
            if (!preg_match('/\A([0-9]+)\.txt\z/', $file, $m)) continue;
            $entries[] = $book . ':' . $m[1];
        }
        usort($entries, static fn ($a, $b) => (int)noNS($b) <=> (int)noNS($a));
        return $entries;
    }

    public function canRequestTranslation(string $id): bool
    {
        global $INPUT;
        $actor = $INPUT->server->str('REMOTE_USER');
        if ($actor === '' || !$this->canRead($id) || empty($this->resolveExecutionChain($id))) return false;
        if (auth_isadmin()) return true;
        return ($this->policy()['allow_user_translate'] ?? 1) === 1;
    }

    public function shouldAutoTranslate(string $id, string $language): bool
    {
        if (!isset(self::LANGUAGES[$language]) || !$this->canRequestTranslation($id)) return false;
        if (($this->policy()['auto_translate'] ?? 1) !== 1) return false;
        try {
            return $this->document($id)->detectLanguage() !== $language;
        } catch (Throwable $error) {
            return false;
        }
    }

    public function detectSourceLanguage(string $id): ?string
    {
        try {
            return $this->canRead($id) ? $this->document($id)->detectLanguage() : null;
        } catch (Throwable $error) {
            return null;
        }
    }

    private function canRead(string $id): bool
    {
        return $id !== '' && cleanID($id) === $id && getNS($id) !== false && ctype_digit(noNS($id))
            && auth_quickaclcheck($id) >= AUTH_READ && page_exists($id);
    }

    private function path(): string
    {
        global $conf;
        return $conf['metadir'] . '/elogtranslate.sqlite3';
    }

    public function store(): ElogTranslationStore
    {
        return $this->store ??= new ElogTranslationStore($this->path());
    }

    private function document(string $id): ElogTranslationDocument
    {
        require_once DOKU_INC . 'lib/tpl/elog/elog_functions.php';
        return new ElogTranslationDocument($id, elog_get_entry_data($id));
    }

    private function current(string $id, string $language): ?array
    {
        if (!isset(self::LANGUAGES[$language]) || !$this->canRead($id)) return null;
        if (!is_file($this->path())) return ['status' => 'missing'];
        $source = $this->document($id);
        $row = $this->store()->defaults($id, $language, $source->hash);
        if (!$row) return ['status' => 'missing'];
        if ($row['source_hash'] !== $source->hash || $row['layout_hash'] !== $source->layout()) return ['status' => 'stale'];
        return ['status' => 'ready', 'source' => $source, 'row' => $row];
    }

    /** Check whether a translation can be offered without counting a translated view. */
    public function hasCurrent(string $id, string $language): bool
    {
        try {
            return ($this->current($id, $language)['status'] ?? '') === 'ready';
        } catch (Throwable $error) {
            return false;
        }
    }

    public function sourceHash(string $id): ?string
    {
        try {
            return $this->canRead($id) ? $this->document($id)->hash : null;
        } catch (Throwable $error) {
            return null;
        }
    }

    /** Preload default translations for a page of list entries in a single DB query. */
    public function preloadListDefaults(array $entryIds, string $language): array
    {
        if (!isset(self::LANGUAGES[$language]) || !$entryIds || !is_file($this->path())) return [];
        try {
            return $this->store()->defaultsForEntries($entryIds, $language);
        } catch (Throwable $error) {
            return [];
        }
    }

    /** Inspect a single list entry using already-loaded entry data and preloaded defaults (no extra file/DB reads). */
    public function inspectListEntry(
        string $id, array $entryData, string $language, array $preloadedDefaults, bool $includeHtml, bool $allowInlineButton
    ): array {
        if (!isset(self::LANGUAGES[$language]) || !$this->canRead($id)) {
            return ['translation' => null, 'can_inline' => false, 'hash' => ''];
        }
        try {
            $source = new ElogTranslationDocument($id, $entryData);
            $row = $preloadedDefaults[$id][$source->hash] ?? null;
            if ($row && ($row['layout_hash'] ?? '') === $source->layout()) {
                $translation = json_decode($row['translation'], true, 512, JSON_THROW_ON_ERROR);
                return [
                    'translation' => [
                        'title' => $translation['title'],
                        'html' => $includeHtml ? $source->render($translation) : null,
                        'profile' => $row['profile'],
                        'model' => $row['model'],
                    ],
                    'can_inline' => false,
                    'hash' => $source->hash,
                ];
            }
            $canInline = $allowInlineButton
                && $this->canRequestTranslation($id)
                && $source->detectLanguage() !== $language;
            return ['translation' => null, 'can_inline' => $canInline, 'hash' => $canInline ? $source->hash : ''];
        } catch (Throwable $error) {
            return ['translation' => null, 'can_inline' => false, 'hash' => ''];
        }
    }

    /** Lightweight read for list views without incrementing stored view counts. */
    public function readForList(string $id, string $language, bool $includeHtml = true): ?array
    {
        try {
            $current = $this->current($id, $language);
            if (($current['status'] ?? '') !== 'ready') return $current;
            $source = $current['source'];
            $row = $current['row'];
            $translation = json_decode($row['translation'], true, 512, JSON_THROW_ON_ERROR);
            return [
                'status' => 'ready',
                'title' => $translation['title'],
                'html' => $includeHtml ? $source->render($translation) : null,
                'profile' => $row['profile'],
                'model' => $row['model'],
            ];
        } catch (Throwable $error) {
            return null;
        }
    }

    /** Render the original entry subject and body HTML for in-place AJAX switching back to original. */
    public function readOriginal(string $id): ?array
    {
        try {
            if (!$this->canRead($id)) return null;
            $source = $this->document($id);
            $html = $source->renderPartial([]);
            return ['status' => 'original', 'title' => $source->title, 'html' => $html];
        } catch (Throwable $error) {
            return null;
        }
    }

    public function read(string $id, string $language): ?array
    {
        try {
            $current = $this->current($id, $language);
            if (($current['status'] ?? '') !== 'ready') return $current;
            $source = $current['source'];
            $row = $current['row'];
            $translation = json_decode($row['translation'], true, 512, JSON_THROW_ON_ERROR);
            $html = $source->render($translation);
            $this->store()->countView($row['id']);
            return [
                'status' => 'ready',
                'title' => $translation['title'],
                'html' => $html,
                'profile' => $row['profile'],
                'model' => $row['model'],
                'started_at' => $row['started_at'],
            ];
        } catch (Throwable $error) {
            return null;
        }
    }

    public function manageSource(string $id): ElogTranslationDocument
    {
        if (!$this->canManage($id)) throw new ElogTranslationProblem('This log entry is unavailable.');
        return $this->document($id);
    }

    /** Enabled profiles applicable to the given log entry (global profiles apply to all logbooks). */
    public function profiles(string $id): array
    {
        if (!$this->canManage($id)) return [];
        return $this->availableProfiles($id);
    }

    private function availableProfiles(string $id): array
    {
        if (!$this->canRead($id)) return [];
        $book = (string)getNS($id);
        return array_filter(
            $this->configuredProfiles(),
            static fn ($profile) => $profile['enabled'] && ($profile['books'] === [] || in_array($book, $profile['books'], true))
        );
    }

    /** Ordered execution chain (explicit primary -> explicit fallback) for on-demand user translation. */
    public function resolveExecutionChain(string $id): array
    {
        $available = $this->availableProfiles($id);
        if (!$available) return [];

        $primary = null;
        $fallback = null;
        foreach ($available as $key => $profile) {
            if ($profile['role'] === 'primary' && $primary === null) $primary = $key;
            if ($profile['role'] === 'fallback' && $fallback === null) $fallback = $key;
        }

        $chain = [];
        if ($primary !== null) $chain[$primary] = $available[$primary];
        if ($fallback !== null && !isset($chain[$fallback])) {
            $chain[$fallback] = $available[$fallback];
        }
        return $chain;
    }

    public function budgetProfiles(): array
    {
        if (!auth_isadmin()) return [];
        $profiles = array_filter($this->configuredProfiles(), static fn ($profile) => $profile['monthly_limit_micros'] !== null);
        return array_map(static fn ($profile) => array_intersect_key($profile, array_flip(['monthly_limit_micros', 'type', 'model'])), $profiles);
    }

    public function profileList(): array
    {
        if (!auth_isadmin()) return [];
        return array_map(static fn ($profile) => [
            'type' => $profile['type'],
            'model' => $profile['model'],
            'url' => $profile['url'],
            'books' => $profile['books'],
            'role' => $profile['role'],
            'enabled' => $profile['enabled'],
            'source' => $profile['source'],
            'has_api_key' => $profile['api_key'] !== '',
            'max_output_tokens' => $profile['max_output_tokens'],
            'output_limit_field' => $profile['output_limit_field'],
            'json_mode' => $profile['json_mode'],
            'reasoning_effort' => $profile['reasoning_effort'],
            'input_usd_per_million' => $profile['raw_rates']['input_usd_per_million'] ?? '',
            'output_usd_per_million' => $profile['raw_rates']['output_usd_per_million'] ?? '',
            'character_usd_per_million' => $profile['raw_rates']['character_usd_per_million'] ?? '',
            'monthly_limit_usd' => $profile['raw_rates']['monthly_limit_usd'] ?? '',
        ], $this->configuredProfiles());
    }

    /** Optional server-level endpoint allowlist. Empty/null means admins can enter any valid http(s) URL. */
    public function allowedOpenAiEndpoints(): ?array
    {
        $config = $this->profileConfig();
        $list = $config['_allowed_endpoints'] ?? $config['_openai_endpoints'] ?? null;
        if (!is_array($list) || $list === []) return null;
        $valid = array_filter($list, [$this, 'validUrl']);
        return array_values(array_unique(array_map(static fn ($url) => rtrim($url, '/'), $valid)));
    }

    public function saveProfile(array $input, bool $isUpdate = false): void
    {
        if (!auth_isadmin()) throw new ElogTranslationProblem('Only administrators can manage translation services.');

        $id = trim((string)($input['profile_id'] ?? ''));
        $type = (string)($input['provider_type'] ?? 'openai');
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,47}\z/', $id) || ctype_digit($id)
            || !in_array($type, ['openai', 'google'], true)) {
            throw new ElogTranslationProblem('Specify a valid profile ID and service type.');
        }

        $staticConfig = $this->profileConfig();
        if (array_key_exists($id, $staticConfig)) {
            throw new ElogTranslationProblem('Profiles defined in conf/elogtranslate.php cannot be modified from the web UI.');
        }

        $existing = is_file($this->path()) ? $this->store()->getProfile($id) : null;
        if ($isUpdate && $existing === null) {
            throw new ElogTranslationProblem('The requested translation profile does not exist.');
        }
        if (!$isUpdate && $existing !== null) {
            throw new ElogTranslationProblem('That profile ID is already in use.');
        }

        require_once DOKU_INC . 'lib/tpl/elog/elog_functions.php';
        $logbooks = elog_get_logbooks();
        $books = array_values(array_unique(array_filter(
            (array)($input['profile_books'] ?? []),
            static fn ($b) => is_string($b) && $b !== ''
        )));
        foreach ($books as $book) {
            if (!in_array($book, $logbooks, true)) {
                throw new ElogTranslationProblem('Select logbooks from the list.');
            }
        }

        $clearApiKey = !empty($input['clear_api_key']);
        $apiKey = (string)($input['api_key'] ?? '');
        $newUrl = $type === 'google'
            ? 'https://translation.googleapis.com/language/translate/v2'
            : rtrim(trim((string)($input['profile_url'] ?? '')), '/');
        if ($isUpdate && $apiKey === '' && !$clearApiKey && is_array($existing)) {
            $oldType = (string)($existing['type'] ?? 'openai');
            $oldUrl = $oldType === 'google'
                ? 'https://translation.googleapis.com/language/translate/v2'
                : rtrim((string)($existing['url'] ?? ''), '/');
            if ($oldType === $type && $this->urlOrigin($oldUrl) === $this->urlOrigin($newUrl)) {
                $apiKey = (string)($existing['api_key'] ?? '');
            }
        }
        if (strlen($apiKey) > 512) throw new ElogTranslationProblem('The API key is too long.');

        $role = (string)($input['profile_role'] ?? 'none');
        if (!in_array($role, ['primary', 'fallback', 'none'], true)) $role = 'none';

        $enabled = array_key_exists('enabled', $input) ? (bool)$input['enabled'] : true;
        $settings = [
            'type' => $type,
            'api_key' => $apiKey,
            'books' => $books,
            'role' => $role,
            'enabled' => $enabled,
        ];

        if ($type === 'google') {
            if ($apiKey === '') throw new ElogTranslationProblem('Enter a Google Cloud Translation API key.');
            $rateFields = ['character_usd_per_million', 'monthly_limit_usd'];
        } else {
            $url = rtrim(trim((string)($input['profile_url'] ?? '')), '/');
            if (!$this->validUrl($url)) {
                throw new ElogTranslationProblem('Enter a valid http(s) OpenAI-compatible base URL.');
            }
            $allowlist = $this->allowedOpenAiEndpoints();
            if ($allowlist !== null && !in_array($url, $allowlist, true)) {
                throw new ElogTranslationProblem('This endpoint URL is not in the server allowlist.');
            }
            $model = trim((string)($input['profile_model'] ?? ''));
            if ($model === '' || strlen($model) > 256 || preg_match('/[\x00-\x1f\x7f]/', $model)) {
                throw new ElogTranslationProblem('Enter a valid model ID.');
            }
            $settings += [
                'url' => $url,
                'model' => $model,
                'json_mode' => !empty($input['json_mode']),
            ];
            $outputLimitField = (string)($input['output_limit_field'] ?? 'max_tokens');
            if (in_array($outputLimitField, ['max_tokens', 'max_completion_tokens'], true)) {
                $settings['output_limit_field'] = $outputLimitField;
            }
            $reasoningEffort = trim((string)($input['reasoning_effort'] ?? ''));
            if ($reasoningEffort !== '') {
                if (!in_array($reasoningEffort, ['none', 'minimal', 'low', 'medium', 'high'], true)) {
                    throw new ElogTranslationProblem('Select a valid reasoning effort level.');
                }
                $settings['reasoning_effort'] = $reasoningEffort;
            }
            $rawMaxOutput = trim((string)($input['max_output_tokens'] ?? ''));
            if ($rawMaxOutput !== '') {
                if (!ctype_digit($rawMaxOutput)) {
                    throw new ElogTranslationProblem('Max output tokens must be a positive integer.');
                }
                $settings['max_output_tokens'] = (int)$rawMaxOutput;
            }
            $rateFields = ['input_usd_per_million', 'output_usd_per_million', 'monthly_limit_usd'];
        }

        foreach ($rateFields as $field) {
            $val = trim((string)($input[$field] ?? ''));
            if ($val !== '') $settings[$field] = $val;
        }

        if ($this->profile($settings, 'ui') === null) {
            throw new ElogTranslationProblem('Check the endpoint URL, model, API key, token limit, pricing and monthly limit.');
        }

        $store = $this->store();
        if ($apiKey !== '' && !@chmod($this->path(), 0600)) {
            throw new ElogTranslationProblem('Could not restrict access to stored API keys.');
        }
        if (!$store->saveProfile($id, $settings, $isUpdate)) {
            throw new ElogTranslationProblem('That profile ID is already in use.');
        }
        $this->profiles = null;
    }

    public function deleteProfile(string $id): void
    {
        if (!auth_isadmin()) throw new ElogTranslationProblem('Only administrators can delete translation services.');
        if (array_key_exists($id, $this->profileConfig())) {
            throw new ElogTranslationProblem('Profiles defined in conf/elogtranslate.php cannot be deleted from the web UI.');
        }
        if (!is_file($this->path()) || !$this->store()->deleteProfile($id)) {
            throw new ElogTranslationProblem('The translation profile could not be deleted.');
        }
        $this->profiles = null;
    }

    public function setProfileRole(string $id, string $role): void
    {
        if (!auth_isadmin()) throw new ElogTranslationProblem('Only administrators can update translation services.');
        if (!in_array($role, ['primary', 'fallback', 'none'], true)) {
            throw new ElogTranslationProblem('Invalid profile role.');
        }
        if (array_key_exists($id, $this->profileConfig())) {
            throw new ElogTranslationProblem('Profiles defined in conf/elogtranslate.php cannot be changed from the web UI.');
        }
        if (!is_file($this->path()) || !$this->store()->setProfileRole($id, $role)) {
            throw new ElogTranslationProblem('The translation profile was not found.');
        }
        $this->profiles = null;
    }

    public function toggleProfile(string $id): void
    {
        if (!auth_isadmin()) throw new ElogTranslationProblem('Only administrators can update translation services.');
        if (array_key_exists($id, $this->profileConfig())) {
            throw new ElogTranslationProblem('Profiles defined in conf/elogtranslate.php cannot be changed from the web UI.');
        }
        $existing = is_file($this->path()) ? $this->store()->getProfile($id) : null;
        if ($existing === null) throw new ElogTranslationProblem('The translation profile was not found.');
        $existing['enabled'] = !($existing['enabled'] ?? true);
        $this->store()->saveProfile($id, $existing, true);
        $this->profiles = null;
    }

    public function testProfile(string $id): array
    {
        if (!auth_isadmin()) throw new ElogTranslationProblem('Only administrators can test translation services.');
        $profile = $this->configuredProfiles()[$id] ?? null;
        if (!$profile) throw new ElogTranslationProblem('The translation profile was not found.');
        if ($profile['type'] === 'google') {
            return [$profile['api_key'] !== '', $profile['api_key'] !== ''
                ? 'Google Cloud Translation profile is configured with an API key.'
                : 'Google Cloud Translation API key is missing.'];
        }
        return ElogTranslationOpenAi::testConnection($profile);
    }

    private function hasRole(string $role): bool
    {
        foreach ($this->configuredProfiles() as $profile) {
            if (($profile['role'] ?? 'none') === $role) return true;
        }
        return false;
    }

    private function profileConfig(): array
    {
        if ($this->profileConfig !== null) return $this->profileConfig;
        $file = DOKU_CONF . 'elogtranslate.php';
        $config = is_file($file) ? require $file : [];
        return $this->profileConfig = is_array($config) ? $config : [];
    }

    private function configuredProfiles(): array
    {
        if ($this->profiles !== null) return $this->profiles;
        $this->profiles = [];

        $static = $this->profileConfig();
        $allowlist = $this->allowedOpenAiEndpoints();
        $entries = [];
        foreach ($static as $key => $profile) {
            if (is_string($key) && !str_starts_with($key, '_') && is_array($profile)) {
                $entries[$key] = ['data' => $profile, 'source' => 'config'];
            }
        }
        if (is_file($this->path())) {
            foreach ($this->store()->profiles() as $key => $profile) {
                if (isset($entries[$key])) continue;
                if (($profile['type'] ?? 'openai') === 'openai' && $allowlist !== null
                    && !in_array(rtrim((string)($profile['url'] ?? ''), '/'), $allowlist, true)) {
                    continue;
                }
                $entries[$key] = ['data' => $profile, 'source' => 'ui'];
            }
        }
        foreach ($entries as $key => $item) {
            if (!preg_match('/\A[a-zA-Z0-9_-]{1,48}\z/', $key)) continue;
            $normalized = $this->profile($item['data'], $item['source']);
            if ($normalized !== null) $this->profiles[$key] = $normalized;
        }
        return $this->profiles;
    }

    private function urlOrigin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return strtolower($parts['scheme'] . '://' . $parts['host']) . $port;
    }

    private function validUrl(mixed $url): bool
    {
        if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) return false;
        $parts = parse_url($url);
        return in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment']);
    }

    private function profile(array $profile, string $source = 'config'): ?array
    {
        $type = $profile['type'] ?? 'openai';
        if (!in_array($type, ['openai', 'google'], true)) return null;
        $google = $type === 'google';
        $url = $profile['url'] ?? ($google ? 'https://translation.googleapis.com/language/translate/v2' : null);
        $model = $profile['model'] ?? ($google ? 'nmt' : null);
        $apiKey = $profile['api_key'] ?? '';
        if (!$this->validUrl($url) || !is_string($model) || trim($model) === ''
            || ($google && $model !== 'nmt') || !is_string($apiKey) || preg_match('/[\x00-\x20\x7f]/', $apiKey)) {
            return null;
        }

        $books = $profile['books'] ?? [];
        if (!is_array($books)) return null;
        $books = array_values(array_unique(array_filter($books, static fn ($b) => is_string($b) && $b !== '')));

        $role = $profile['role'] ?? 'none';
        if (!in_array($role, ['primary', 'fallback', 'none'], true)) $role = 'none';
        $enabled = array_key_exists('enabled', $profile) ? (bool)$profile['enabled'] : true;
        $jsonMode = !empty($profile['json_mode']);

        $rates = [];
        $rawRates = [];
        $rateSettings = [
            'input_rate_micros' => 'input_usd_per_million',
            'output_rate_micros' => 'output_usd_per_million',
            'character_rate_micros' => 'character_usd_per_million',
        ];
        foreach ($rateSettings as $field => $setting) {
            $raw = $profile[$setting] ?? null;
            if ($raw === '') $raw = null;
            $rates[$field] = ElogTranslationBilling::micros($raw);
            if ($raw !== null && ($rates[$field] === null || $rates[$field] > 10000000000)) return null;
            if ($raw !== null) $rawRates[$setting] = (string)$raw;
        }
        if (($google && ($rates['input_rate_micros'] !== null || $rates['output_rate_micros'] !== null))
            || (!$google && $rates['character_rate_micros'] !== null)) {
            return null;
        }

        $rawLimit = $profile['monthly_limit_usd'] ?? null;
        if ($rawLimit === '') $rawLimit = null;
        $limit = ElogTranslationBilling::micros($rawLimit);
        if ($rawLimit !== null) {
            if ($limit === null || $limit <= 0) return null;
            $priced = array_sum($rates) > 0;
            if (!$priced) return null;
            if (!$google && ($rates['input_rate_micros'] === null || $rates['output_rate_micros'] === null)) return null;
            $rawRates['monthly_limit_usd'] = (string)$rawLimit;
        }

        $maxOutput = $profile['max_output_tokens'] ?? null;
        if ($maxOutput !== null && (!is_int($maxOutput) || $maxOutput < 1 || $maxOutput > 131072)) return null;
        $outputLimitField = $profile['output_limit_field'] ?? 'max_tokens';
        if (!in_array($outputLimitField, ['max_tokens', 'max_completion_tokens'], true)) return null;
        $reasoningEffort = $profile['reasoning_effort'] ?? null;
        if ($reasoningEffort === '') $reasoningEffort = null;
        if ($reasoningEffort !== null && !in_array($reasoningEffort, ['none', 'minimal', 'low', 'medium', 'high'], true)) return null;

        return [
            'type' => $type,
            'url' => rtrim($url, '/'),
            'model' => trim($model),
            'api_key' => $apiKey,
            'books' => $books,
            'role' => $role,
            'enabled' => $enabled,
            'source' => $source,
            'json_mode' => $jsonMode,
            'reasoning_effort' => $reasoningEffort,
            'monthly_limit_micros' => $limit,
            'max_output_tokens' => $maxOutput,
            'output_limit_field' => $outputLimitField,
            'raw_rates' => $rawRates,
        ] + $rates;
    }

    /** Admin generation for an explicit profile, optionally publishing immediately. */
    public function generate(
        string $id, string $language, string $profileKey, string $requestKey, string $hash, string $actor, bool $autoPublish = false
    ): string {
        $source = $this->manageSource($id);
        $profile = $this->profiles($id)[$profileKey] ?? null;
        if (!$profile) throw new ElogTranslationProblem('This service is unavailable for the selected logbook.');
        if ($profile['type'] === 'openai' && $source->chunkCount() > 1) {
            [$status, $attemptId, $message] = $this->executeChunkedAttempt(
                $source, $id, $language, $profileKey, $profile, $requestKey, $hash, $actor
            );
        } else {
            [$status, $attemptId, $message] = $this->executeAttempt(
                $source, $id, $language, $profileKey, $profile, $requestKey, $hash, $actor
            );
        }
        if ($status === 'duplicate') return 'This generation request has already been submitted.';
        if ($status !== 'success') throw new ElogTranslationProblem($message);
        if ($autoPublish && $attemptId !== null) {
            $this->store()->publish($id, $hash, $language, $attemptId, $source->layout());
            return 'Translation generated and published as the default.';
        }
        return 'Translation candidate generated. Review it before setting it as the default.';
    }

    /** Chunked execution for long entries on a single OpenAI-compatible profile (improves small/local model reliability). */
    private function executeChunkedAttempt(
        ElogTranslationDocument $source, string $id, string $language, string $profileKey,
        array $profile, string $requestKey, string $hash, string $actor
    ): array {
        if ($hash !== $source->hash) {
            throw new ElogTranslationProblem('The source changed. Review the current entry and try again.');
        }
        if (!isset(self::LANGUAGES[$language]) || !preg_match('/\A[a-f0-9]{32}\z/', $requestKey) || $actor === '') {
            throw new ElogTranslationProblem('Invalid translation request.');
        }
        if (strlen($source->title) + strlen($source->body) > 60000) {
            throw new ElogTranslationProblem('This entry exceeds the translation size limit of 60,000 bytes.');
        }

        $totalChunks = $source->chunkCount();
        $reservedOutput = ($profile['max_output_tokens'] ?? 4096) * $totalChunks;
        $reservedUsage = ['input_tokens' => strlen($source->title) + strlen($source->body) + 512 * $totalChunks, 'output_tokens' => $reservedOutput];
        $attempt = $this->store()->reserve([
            'request_key' => $requestKey,
            'entry' => $id,
            'source_hash' => $hash,
            'language' => $language,
            'profile' => $profileKey,
            'model' => $profile['model'],
            'prompt_version' => ElogTranslationDocument::PROMPT_VERSION,
            'actor' => $actor,
            'book' => getNS($id),
            'provider' => $profile['type'],
            'input_rate_micros' => $profile['input_rate_micros'],
            'output_rate_micros' => $profile['output_rate_micros'],
            'character_rate_micros' => $profile['character_rate_micros'],
        ], $profile['monthly_limit_micros'], ElogTranslationBilling::cost($profile, $reservedUsage) ?? 0);
        if ($attempt === null) return ['duplicate', null, ''];
        if ($attempt === false) return ['limit', null, 'The profile has reached its monthly translation limit.'];

        $started = hrtime(true);
        $usage = ['input_tokens' => 0, 'output_tokens' => 0];
        $hasUsage = false;
        $title = $source->title;
        $body = [];
        $state = 'success';
        $message = '';

        for ($chunkIndex = 0; $chunkIndex < $totalChunks; $chunkIndex++) {
            $input = $source->promptChunk($chunkIndex);
            $chunkOk = false;
            for ($try = 0; $try < 2; $try++) {
                try {
                    $request = ElogTranslationOpenAi::request($profile, self::LANGUAGES[$language], $input);
                    [$cState, $cUsage, $output, $cMessage] = ElogTranslationOpenAi::translate($profile, $request);
                } catch (Throwable $error) {
                    $cState = 'unknown'; $cUsage = []; $output = null;
                    $cMessage = 'The provider request did not complete. Usage is unconfirmed.';
                }
                if (isset($cUsage['input_tokens'])) { $usage['input_tokens'] += (int)$cUsage['input_tokens']; $hasUsage = true; }
                if (isset($cUsage['output_tokens'])) { $usage['output_tokens'] += (int)$cUsage['output_tokens']; $hasUsage = true; }
                if ($cState === 'success' && is_array($output)) {
                    try {
                        $accepted = $source->acceptChunk($chunkIndex, $input, $output);
                        if ($chunkIndex === 0 && is_string($accepted['title'])) $title = $accepted['title'];
                        foreach ($accepted['body'] as $part) $body[] = $part;
                        $state = 'success';
                        $message = '';
                        $chunkOk = true;
                        break;
                    } catch (RuntimeException $error) {
                        $cState = 'failed';
                        $cMessage = $error->getMessage();
                    }
                }
                $state = $cState;
                $message = $cMessage;
                if ($cState === 'unknown') break;
            }
            if (!$chunkOk) break;
        }

        $elapsed = (int)((hrtime(true) - $started) / 1e6);
        $finalUsage = $hasUsage ? $usage : [];
        $translation = $state === 'success' ? ['title' => $title, 'body' => $body] : null;
        $this->store()->finish(
            $attempt, $state, $elapsed, $finalUsage, ElogTranslationBilling::cost($profile, $finalUsage),
            $source->layout(), $translation, $state === 'success' ? null : $message
        );
        return [$state, $attempt, $message];
    }

    /** On-demand translation for any logged-in user with read access, using primary -> fallback chain. */
    public function translateForUser(string $id, string $language, string $requestKey, string $hash, string $actor): array
    {
        if ($actor === '' || !$this->canRead($id)) {
            throw new ElogTranslationProblem('You must be signed in with read access to translate this entry.', 403);
        }
        if (!isset(self::LANGUAGES[$language]) || !preg_match('/\A[a-f0-9]{32}\z/', $requestKey)) {
            throw new ElogTranslationProblem('Invalid translation request.', 400);
        }
        $source = $this->document($id);
        if ($hash !== '' && $hash !== $source->hash) {
            throw new ElogTranslationProblem('The entry changed. Reload and try translating again.', 409);
        }
        $hash = $source->hash;

        // Avoid duplicate billing if a current default translation already exists.
        $existing = $this->current($id, $language);
        if (($existing['status'] ?? '') === 'ready') {
            return ['status' => 'ready', 'used_fallback' => false, 'profile' => null];
        }

        $policy = $this->policy();
        $isAdmin = auth_isadmin();
        if (!$isAdmin && ($policy['allow_user_translate'] ?? 1) !== 1) {
            throw new ElogTranslationProblem('On-demand translation is currently restricted to administrators.', 403);
        }
        $policyCheck = $policy + ['is_admin' => $isAdmin];

        $chain = $this->resolveExecutionChain($id);
        if (!$chain) {
            throw new ElogTranslationProblem('No translation service is configured for this logbook.', 400);
        }

        $lastError = 'Translation failed.';
        $lastStatus = 502;
        $index = 0;
        foreach ($chain as $profileKey => $profile) {
            $attemptKey = $index === 0 ? $requestKey : md5($requestKey . ':' . $profileKey);
            $index++;
            try {
                [$status, $attemptId, $message] = $this->executeAttempt(
                    $source, $id, $language, $profileKey, $profile, $attemptKey, $hash, $actor,
                    $index === 1 ? $policyCheck : null
                );
            } catch (ElogTranslationProblem $problem) {
                if ($problem->httpStatus === 429 || $problem->httpStatus === 409 || $problem->httpStatus === 403) {
                    throw $problem;
                }
                $lastError = $problem->getMessage();
                $lastStatus = $problem->httpStatus;
                continue;
            }
            if ($status === 'duplicate') {
                return ['status' => 'duplicate', 'used_fallback' => $index > 1, 'profile' => $profileKey];
            }
            if ($status === 'success' && $attemptId !== null) {
                if (!$this->store()->publish($id, $hash, $language, $attemptId, $source->layout())) {
                    throw new ElogTranslationProblem('The translation could not be published.', 500);
                }
                return ['status' => 'published', 'used_fallback' => $index > 1, 'profile' => $profileKey];
            }
            $lastError = $message !== '' ? $message : $lastError;
            $lastStatus = $status === 'limit' ? 429 : 502;
        }
        throw new ElogTranslationProblem($lastError, $lastStatus);
    }

    /** Progressive chunk-by-chunk translation for logged-in readers; reserves budget per provider call and verifies completeness. */
    public function translateChunkForUser(
        string $id, string $language, string $requestKey, string $hash, string $actor, int $chunkIndex
    ): array {
        if ($actor === '' || !$this->canRead($id)) {
            throw new ElogTranslationProblem('You must be signed in with read access to translate this entry.', 403);
        }
        if (!isset(self::LANGUAGES[$language]) || !preg_match('/\A[a-f0-9]{32}\z/', $requestKey) || $chunkIndex < 0) {
            throw new ElogTranslationProblem('Invalid translation request.', 400);
        }
        $source = $this->document($id);
        if ($hash !== '' && $hash !== $source->hash) {
            throw new ElogTranslationProblem('The entry changed. Reload and try translating again.', 409);
        }
        $hash = $source->hash;

        $existing = $this->current($id, $language);
        if (($existing['status'] ?? '') === 'ready') {
            $rendered = $this->read($id, $language);
            return [
                'status' => 'ready', 'done' => true, 'chunk' => 1, 'total_chunks' => 1,
                'used_fallback' => false,
                'title' => $rendered['title'] ?? $source->title,
                'html' => $rendered['html'] ?? '',
                'profile' => $rendered['profile'] ?? '',
                'model' => $rendered['model'] ?? '',
            ];
        }

        $totalChunks = $source->chunkCount();
        if ($totalChunks <= 1) {
            $res = $this->translateForUser($id, $language, $requestKey, $hash, $actor);
            $rendered = $this->read($id, $language);
            return [
                'status' => $res['status'] ?? 'published', 'done' => true, 'chunk' => 1, 'total_chunks' => 1,
                'used_fallback' => !empty($res['used_fallback']),
                'title' => $rendered['title'] ?? $source->title,
                'html' => $rendered['html'] ?? '',
                'profile' => $rendered['profile'] ?? '',
                'model' => $rendered['model'] ?? '',
            ];
        }

        if ($chunkIndex >= $totalChunks) {
            throw new ElogTranslationProblem('Invalid translation chunk index.', 400);
        }

        $chain = $this->resolveExecutionChain($id);
        if (!$chain) throw new ElogTranslationProblem('No translation service is configured for this logbook.', 400);
        if (strlen($source->title) + strlen($source->body) > 60000) {
            throw new ElogTranslationProblem('This entry exceeds the translation size limit of 60,000 bytes.', 400);
        }

        $policy = $this->policy();
        $isAdmin = auth_isadmin();
        if (!$isAdmin && ($policy['allow_user_translate'] ?? 1) !== 1) {
            throw new ElogTranslationProblem('On-demand translation is currently restricted to administrators.', 403);
        }

        $jobFile = $this->chunkJobPath($requestKey, $actor);
        if ($chunkIndex === 0 && !is_file($jobFile)) {
            $job = [
                'entry' => $id, 'language' => $language, 'source_hash' => $hash, 'actor' => $actor,
                'next_chunk' => 0, 'title' => null, 'body' => [], 'elapsed_ms' => 0,
                'input_tokens' => 0, 'output_tokens' => 0, 'billed_characters' => 0,
                'used_fallback' => false, 'primary_profile' => null, 'final_profile' => null,
            ];
        } else {
            if (!is_file($jobFile)) throw new ElogTranslationProblem('Translation session expired. Please reload.', 409);
            $job = json_decode((string)file_get_contents($jobFile), true);
            if (!is_array($job) || ($job['entry'] ?? '') !== $id || ($job['language'] ?? '') !== $language
                || ($job['source_hash'] ?? '') !== $hash || ($job['actor'] ?? '') !== $actor) {
                throw new ElogTranslationProblem('Invalid translation session.', 400);
            }
            $expected = (int)($job['next_chunk'] ?? 0);
            if ($chunkIndex < $expected) {
                $profKey = $job['final_profile'] ?? array_key_first($chain);
                return [
                    'status' => 'partial', 'done' => false,
                    'chunk' => $expected, 'total_chunks' => $totalChunks,
                    'used_fallback' => !empty($job['used_fallback']),
                    'title' => $job['title'] ?? $source->title,
                    'html' => $source->renderPartial($job['body']),
                    'profile' => (string)$profKey,
                    'model' => $chain[$profKey]['model'] ?? '',
                ];
            }
            if ($chunkIndex > $expected) {
                throw new ElogTranslationProblem('Out-of-order translation chunk request.', 400);
            }
        }

        $input = $source->promptChunk($chunkIndex);
        $lastError = 'Translation failed.';
        $lastStatus = 502;
        $accepted = null;
        $usedProfileKey = null;
        $usedProfile = null;
        $usedFallbackOnChunk = false;
        $attemptIndex = 0;

        foreach ($chain as $profileKey => $profile) {
            $attemptIndex++;
            $google = $profile['type'] === 'google';
            try {
                if ($google) {
                    $req = ElogTranslationGoogle::request($language, $input);
                    $reservedUsage = ['billed_characters' => $req[3]];
                } else {
                    $req = ElogTranslationOpenAi::request($profile, self::LANGUAGES[$language], $input);
                    $reservedUsage = ['input_tokens' => strlen($req) + 256, 'output_tokens' => $profile['max_output_tokens'] ?? 2048];
                }
            } catch (ElogTranslationProblem $problem) {
                $lastError = $problem->getMessage();
                $lastStatus = $problem->httpStatus;
                continue;
            }

            $chunkAttemptKey = md5($requestKey . ':c' . $chunkIndex . ':' . $profileKey);
            $policyCheck = ($chunkIndex === 0 && $attemptIndex === 1) ? ($policy + ['is_admin' => $isAdmin]) : null;
            $chunkAttemptId = $this->store()->reserve([
                'request_key' => $chunkAttemptKey,
                'entry' => $id,
                'source_hash' => $hash,
                'language' => $language,
                'profile' => $profileKey,
                'model' => $profile['model'],
                'prompt_version' => $google ? 'google-nmt-1' : ElogTranslationDocument::PROMPT_VERSION,
                'actor' => $actor,
                'book' => getNS($id),
                'provider' => $profile['type'],
                'input_rate_micros' => $profile['input_rate_micros'],
                'output_rate_micros' => $profile['output_rate_micros'],
                'character_rate_micros' => $profile['character_rate_micros'],
            ], $profile['monthly_limit_micros'], ElogTranslationBilling::cost($profile, $reservedUsage) ?? 0, $policyCheck);

            if (is_string($chunkAttemptId)) {
                [$kind, $errMsg] = explode(':', $chunkAttemptId, 2);
                throw new ElogTranslationProblem($errMsg, $kind === 'pending' ? 409 : 429);
            }
            if ($chunkAttemptId === false) {
                $lastError = 'The profile has reached its monthly translation limit.';
                $lastStatus = 429;
                continue;
            }
            if ($chunkAttemptId === null) {
                $lastError = 'Duplicate chunk submission.';
                $lastStatus = 409;
                continue;
            }

            $started = hrtime(true);
            try {
                [$state, $usage, $output, $message] = $google
                    ? ElogTranslationGoogle::translate($profile, $req)
                    : ElogTranslationOpenAi::translate($profile, $req);
            } catch (Throwable $error) {
                $state = 'unknown'; $usage = []; $output = null;
                $message = 'The provider request did not complete.';
            }
            $elapsed = (int)((hrtime(true) - $started) / 1e6);

            $chunkAccepted = null;
            if ($state === 'success' && is_array($output)) {
                try {
                    $chunkAccepted = $source->acceptChunk($chunkIndex, $input, $output);
                } catch (RuntimeException $error) {
                    $state = 'failed';
                    $message = $error->getMessage();
                }
            }

            $isFinalChunk = ($chunkIndex + 1) >= $totalChunks;
            $chunkBodyToStore = null;
            if ($state === 'success' && $chunkAccepted !== null && $isFinalChunk) {
                $assembled = $job['body'];
                $offset = $chunkIndex * ElogTranslationDocument::CHUNK_SIZE;
                foreach ($chunkAccepted['body'] as $k => $text) {
                    $assembled[$offset + $k] = $text;
                }
                if (count($assembled) !== $source->slotCount()) {
                    $state = 'failed';
                    $message = 'Incomplete chunked translation.';
                    $chunkAccepted = null;
                } else {
                    ksort($assembled);
                    $chunkBodyToStore = [
                        'title' => is_string($job['title']) ? $job['title'] : ($chunkAccepted['title'] ?? $source->title),
                        'body' => array_values($assembled),
                    ];
                }
            }

            $this->store()->finish(
                $chunkAttemptId,
                $state === 'success' ? ($isFinalChunk ? 'success' : 'chunk') : $state,
                $elapsed,
                $usage,
                ElogTranslationBilling::cost($profile, $usage),
                $source->layout(),
                $chunkBodyToStore,
                $state === 'success' ? null : $message
            );

            if ($state === 'success' && $chunkAccepted !== null) {
                $accepted = $chunkAccepted;
                $usedProfileKey = $profileKey;
                $usedProfile = $profile;
                $usedFallbackOnChunk = $attemptIndex > 1;
                if ($isFinalChunk) {
                    if (!$this->store()->publish($id, $hash, $language, $chunkAttemptId, $source->layout())) {
                        @unlink($jobFile);
                        throw new ElogTranslationProblem('The translation could not be published.', 500);
                    }
                }
                break;
            }
            $lastError = $message !== '' ? $message : $lastError;
            $lastStatus = 502;
        }

        if ($accepted === null || $usedProfile === null || $usedProfileKey === null) {
            @unlink($jobFile);
            throw new ElogTranslationProblem($lastError, $lastStatus);
        }

        if ($chunkIndex === 0 && is_string($accepted['title'])) {
            $job['title'] = $accepted['title'];
            $job['primary_profile'] = $usedProfileKey;
        }
        $offset = $chunkIndex * ElogTranslationDocument::CHUNK_SIZE;
        foreach ($accepted['body'] as $k => $text) {
            $job['body'][$offset + $k] = $text;
        }
        $job['next_chunk'] = $chunkIndex + 1;
        if ($usedFallbackOnChunk) $job['used_fallback'] = true;
        $job['final_profile'] = $usedProfileKey;

        $isLast = ($chunkIndex + 1) >= $totalChunks;
        if (!$isLast) {
            @mkdir(dirname($jobFile), 0700, true);
            file_put_contents($jobFile, json_encode($job, JSON_UNESCAPED_UNICODE), LOCK_EX);
            return [
                'status' => 'partial', 'done' => false,
                'chunk' => $chunkIndex + 1, 'total_chunks' => $totalChunks,
                'used_fallback' => $job['used_fallback'],
                'title' => $job['title'] ?? $source->title,
                'html' => $source->renderPartial($job['body']),
                'profile' => $usedProfileKey,
                'model' => $usedProfile['model'],
            ];
        }

        @unlink($jobFile);
        ksort($job['body']);
        $finalTranslation = [
            'title' => is_string($job['title']) ? $job['title'] : $source->title,
            'body' => array_values($job['body']),
        ];
        return [
            'status' => 'published', 'done' => true,
            'chunk' => $totalChunks, 'total_chunks' => $totalChunks,
            'used_fallback' => $job['used_fallback'],
            'title' => $finalTranslation['title'],
            'html' => $source->render($finalTranslation),
            'profile' => $usedProfileKey,
            'model' => $usedProfile['model'],
        ];
    }

    private function chunkJobPath(string $requestKey, string $actor): string
    {
        global $conf;
        $dir = rtrim((string)($conf['tmpdir'] ?? sys_get_temp_dir()), '/') . '/elogtranslate_jobs';
        return $dir . '/' . hash('sha256', $requestKey . ':' . $actor) . '.json';
    }

    private function executeAttempt(
        ElogTranslationDocument $source, string $id, string $language, string $profileKey,
        array $profile, string $requestKey, string $hash, string $actor, ?array $policyCheck = null
    ): array {
        if ($hash !== $source->hash) {
            throw new ElogTranslationProblem('The source changed. Review the current entry and try again.', 409);
        }
        if (!isset(self::LANGUAGES[$language]) || !preg_match('/\A[a-f0-9]{32}\z/', $requestKey) || $actor === '') {
            throw new ElogTranslationProblem('Invalid translation request.', 400);
        }
        if (strlen($source->title) + strlen($source->body) > 60000) {
            throw new ElogTranslationProblem('This entry exceeds the translation size limit of 60,000 bytes.', 400);
        }
        $input = $source->prompt();
        $google = $profile['type'] === 'google';
        if ($google) {
            $request = ElogTranslationGoogle::request($language, $input);
            $reservedUsage = ['billed_characters' => $request[3]];
        } else {
            $request = ElogTranslationOpenAi::request($profile, self::LANGUAGES[$language], $input);
            $reservedOutput = $profile['max_output_tokens'] ?? 4096;
            $reservedUsage = ['input_tokens' => strlen($request) + 256, 'output_tokens' => $reservedOutput];
        }

        $attempt = $this->store()->reserve([
            'request_key' => $requestKey,
            'entry' => $id,
            'source_hash' => $hash,
            'language' => $language,
            'profile' => $profileKey,
            'model' => $profile['model'],
            'prompt_version' => $google ? 'google-nmt-1' : ElogTranslationDocument::PROMPT_VERSION,
            'actor' => $actor,
            'book' => getNS($id),
            'provider' => $profile['type'],
            'input_rate_micros' => $profile['input_rate_micros'],
            'output_rate_micros' => $profile['output_rate_micros'],
            'character_rate_micros' => $profile['character_rate_micros'],
        ], $profile['monthly_limit_micros'], ElogTranslationBilling::cost($profile, $reservedUsage) ?? 0, $policyCheck);
        if (is_string($attempt)) {
            [$kind, $errMsg] = explode(':', $attempt, 2);
            throw new ElogTranslationProblem($errMsg, $kind === 'pending' ? 409 : 429);
        }
        if ($attempt === null) return ['duplicate', null, ''];
        if ($attempt === false) return ['limit', null, 'The profile has reached its monthly translation limit.'];

        $started = hrtime(true);
        try {
            [$state, $usage, $output, $message] = $google
                ? ElogTranslationGoogle::translate($profile, $request)
                : ElogTranslationOpenAi::translate($profile, $request);
        } catch (Throwable $error) {
            [$state, $usage, $output, $message] = ['unknown', [], null, 'The provider request did not complete. Usage is unconfirmed.'];
        }
        $elapsed = (int)((hrtime(true) - $started) / 1e6);
        $translation = null;
        if ($state === 'success') {
            try {
                $translation = $source->accept($input, $output);
            } catch (RuntimeException $error) {
                $state = 'failed';
                $message = $error->getMessage();
            }
        }
        $this->store()->finish(
            $attempt, $state, $elapsed, $usage, ElogTranslationBilling::cost($profile, $usage),
            $source->layout(), $translation, $state === 'success' ? null : $message
        );
        return [$state, $attempt, $message];
    }

    public function publish(string $id, string $language, int $candidate, string $hash): void
    {
        $source = $this->manageSource($id);
        if ($hash !== $source->hash || !isset(self::LANGUAGES[$language])
            || !$this->store()->publish($id, $hash, $language, $candidate, $source->layout())) {
            throw new ElogTranslationProblem('Choose a candidate for the current source and language.');
        }
    }
}
