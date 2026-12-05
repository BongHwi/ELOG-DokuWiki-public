<?php

/** Private translation state, shared by the admin and entry views. */
final class ElogTranslationStore
{
    private const SCHEMA_VERSION = 5;
    private PDO $db;

    public function __construct(string $path)
    {
        $this->db = new PDO('sqlite:' . $path);
        $this->db->exec('PRAGMA busy_timeout = 5000');
        $this->db->exec('PRAGMA foreign_keys = ON');
        if ((int)$this->db->query('PRAGMA user_version')->fetchColumn() === self::SCHEMA_VERSION) return;
        $this->write(function () {
            $version = (int)$this->db->query('PRAGMA user_version')->fetchColumn();
            if ($version === self::SCHEMA_VERSION) return;
            if ($version > self::SCHEMA_VERSION) throw new RuntimeException('Unsupported translation database version.');
            $this->migrate($version);
        });
    }

    private function migrate(int $version): void
    {
        if ($version === 0) $this->db->exec("
            CREATE TABLE IF NOT EXISTS attempts (
                id INTEGER PRIMARY KEY,
                request_key TEXT NOT NULL UNIQUE,
                entry TEXT NOT NULL,
                source_hash TEXT NOT NULL,
                language TEXT NOT NULL,
                profile TEXT NOT NULL,
                model TEXT NOT NULL,
                prompt_version TEXT NOT NULL,
                actor TEXT NOT NULL,
                started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                elapsed_ms INTEGER,
                state TEXT NOT NULL DEFAULT 'pending',
                input_tokens INTEGER,
                output_tokens INTEGER,
                layout_hash TEXT,
                translation TEXT,
                views INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS attempts_entry ON attempts (entry, language, source_hash);
            CREATE TABLE IF NOT EXISTS defaults (
                entry TEXT NOT NULL,
                language TEXT NOT NULL,
                source_hash TEXT NOT NULL,
                attempt INTEGER NOT NULL REFERENCES attempts(id),
                PRIMARY KEY (entry, language, source_hash)
            );
        ");
        if ($version < 2) {
            $this->db->exec("
            ALTER TABLE attempts ADD COLUMN book TEXT NOT NULL DEFAULT '';
            ALTER TABLE attempts ADD COLUMN provider TEXT NOT NULL DEFAULT 'openai';
            ALTER TABLE attempts ADD COLUMN billed_characters INTEGER;
            ALTER TABLE attempts ADD COLUMN input_rate_micros INTEGER;
            ALTER TABLE attempts ADD COLUMN output_rate_micros INTEGER;
            ALTER TABLE attempts ADD COLUMN character_rate_micros INTEGER;
            ALTER TABLE attempts ADD COLUMN estimated_micros INTEGER;
            ALTER TABLE attempts ADD COLUMN held_micros INTEGER NOT NULL DEFAULT 0;
            CREATE INDEX attempts_profile_month ON attempts (profile, started_at);
            CREATE INDEX attempts_month ON attempts (started_at);
            ");
            $entries = $this->db->query('SELECT DISTINCT entry FROM attempts')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($entries as $entry) {
                $this->query('UPDATE attempts SET book = ? WHERE entry = ?', [(string)getNS($entry), $entry]);
            }
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS provider_profiles (id TEXT PRIMARY KEY, settings TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
        if ($version < 5) {
            $cols = $this->db->query('PRAGMA table_info(attempts)')->fetchAll(PDO::FETCH_COLUMN, 1);
            if (!in_array('error_message', $cols, true)) {
                $this->db->exec('ALTER TABLE attempts ADD COLUMN error_message TEXT');
            }
        }
        $this->db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
    }

    /** Serialize schema updates and budget checks without holding a write lock during HTTP calls. */
    private function write(callable $callback): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $callback();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    private function query(string $sql, array $params): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    public function profiles(): array
    {
        $profiles = [];
        foreach ($this->db->query('SELECT id, settings FROM provider_profiles ORDER BY id') as $row) {
            $profile = json_decode($row['settings'], true);
            if (is_array($profile)) $profiles[$row['id']] = $profile;
        }
        return $profiles;
    }

    public function getProfile(string $id): ?array
    {
        $raw = $this->query('SELECT settings FROM provider_profiles WHERE id = ?', [$id])->fetchColumn();
        if (!is_string($raw)) return null;
        $profile = json_decode($raw, true);
        return is_array($profile) ? $profile : null;
    }

    public function saveProfile(string $id, array $settings, bool $overwrite = false): bool
    {
        return $this->write(function () use ($id, $settings, $overwrite): bool {
            $role = $settings['role'] ?? 'none';
            if ($role === 'primary' || $role === 'fallback') {
                $this->clearRole($role, $id);
            }
            $json = json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if ($overwrite) {
                $this->query(
                    'INSERT INTO provider_profiles (id, settings) VALUES (?, ?)
                     ON CONFLICT(id) DO UPDATE SET settings = excluded.settings',
                    [$id, $json]
                );
                return true;
            }
            return $this->query(
                'INSERT INTO provider_profiles (id, settings) VALUES (?, ?) ON CONFLICT(id) DO NOTHING',
                [$id, $json]
            )->rowCount() === 1;
        });
    }

    public function deleteProfile(string $id): bool
    {
        return $this->query('DELETE FROM provider_profiles WHERE id = ?', [$id])->rowCount() === 1;
    }

    public function setProfileRole(string $id, string $role): bool
    {
        return $this->write(function () use ($id, $role): bool {
            $profile = $this->getProfile($id);
            if ($profile === null) return false;
            if ($role === 'primary' || $role === 'fallback') {
                $this->clearRole($role, $id);
            }
            $profile['role'] = $role;
            $this->query(
                'UPDATE provider_profiles SET settings = ? WHERE id = ?',
                [json_encode($profile, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $id]
            );
            return true;
        });
    }

    private function clearRole(string $role, string $exceptId): void
    {
        foreach ($this->profiles() as $existingId => $existing) {
            if ($existingId === $exceptId || ($existing['role'] ?? 'none') !== $role) continue;
            $existing['role'] = 'none';
            $this->query(
                'UPDATE provider_profiles SET settings = ? WHERE id = ?',
                [json_encode($existing, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $existingId]
            );
        }
    }

    public function getSettings(): array
    {
        $result = [];
        foreach ($this->db->query('SELECT key, value FROM settings') as $row) {
            $result[$row['key']] = $row['value'];
        }
        return $result;
    }

    public function saveSettings(array $values): void
    {
        $this->write(function () use ($values): void {
            foreach ($values as $key => $value) {
                $this->query(
                    'INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value',
                    [(string)$key, (string)$value]
                );
            }
        });
    }

    public function countActorAttempts(string $actor, string $window): int
    {
        return (int)$this->query(
            "SELECT COUNT(*) FROM attempts WHERE actor = ? AND started_at >= datetime('now', ?)",
            [$actor, $window]
        )->fetchColumn();
    }

    public function countGlobalAttempts(string $window): int
    {
        return (int)$this->query(
            "SELECT COUNT(*) FROM attempts WHERE started_at >= datetime('now', ?)",
            [$window]
        )->fetchColumn();
    }

    public function countActivePending(int $windowSeconds = 90): int
    {
        return (int)$this->query(
            "SELECT COUNT(*) FROM attempts WHERE state = 'pending' AND started_at >= datetime('now', ?)",
            ['-' . max(1, $windowSeconds) . ' seconds']
        )->fetchColumn();
    }

    /** True when a human user has an active or very recent translation request so batch jobs can yield GPU priority. */
    public function hasRecentUserAttempt(int $windowSeconds = 30): bool
    {
        $found = $this->query(
            "SELECT 1 FROM attempts
             WHERE actor <> 'scheduler'
               AND (
                 (state = 'pending' AND started_at >= datetime('now', '-90 seconds'))
                 OR started_at >= datetime('now', ?)
               )
             LIMIT 1",
            ['-' . max(1, $windowSeconds) . ' seconds']
        )->fetchColumn();
        return (bool)$found;
    }

    public function overviewStats(): array
    {
        $month = $this->query(
            "SELECT COUNT(*) AS attempts,
                    COALESCE(SUM(state = 'success'), 0) AS successes,
                    COALESCE(SUM(state <> 'success'), 0) AS failures,
                    COALESCE(SUM(estimated_micros), 0) AS estimated_micros
             FROM attempts WHERE started_at >= date('now', 'start of month')",
            []
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $today = (int)$this->query(
            "SELECT COUNT(*) FROM attempts WHERE started_at >= date('now')",
            []
        )->fetchColumn();
        return [
            'today_attempts' => $today,
            'month_attempts' => (int)($month['attempts'] ?? 0),
            'month_successes' => (int)($month['successes'] ?? 0),
            'month_failures' => (int)($month['failures'] ?? 0),
            'month_estimated_micros' => (int)($month['estimated_micros'] ?? 0),
        ];
    }

    public function monthActorUsage(): array
    {
        return $this->query(
            "SELECT actor, COUNT(*) AS attempts, SUM(state = 'success') AS successes,
             SUM(state = 'failed') AS failures, SUM(input_tokens) AS input_tokens,
             SUM(output_tokens) AS output_tokens, SUM(estimated_micros) AS estimated_micros
             FROM attempts WHERE started_at >= date('now', 'start of month')
             GROUP BY actor ORDER BY attempts DESC, actor ASC",
            []
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function hasRecentPending(string $entry, string $language, string $sourceHash, int $windowSeconds = 90): bool
    {
        $count = $this->query(
            "SELECT 1 FROM attempts
             WHERE entry = ? AND language = ? AND source_hash = ? AND state = 'pending'
               AND started_at >= datetime('now', ?) LIMIT 1",
            [$entry, $language, $sourceHash, '-' . max(1, $windowSeconds) . ' seconds']
        )->fetchColumn();
        return (bool)$count;
    }

    /** Return the attempt ID, null for an already submitted key, false for budget, or an error string for user policy limits. */
    public function reserve(array $attempt, ?int $limit, int $hold, ?array $policyCheck = null): int|false|null|string
    {
        return $this->write(function () use ($attempt, $limit, $hold, $policyCheck) {
            if ($this->query('SELECT 1 FROM attempts WHERE request_key = ?', [$attempt['request_key']])->fetchColumn()) return null;
            if ($policyCheck !== null) {
                if ($this->hasRecentPending($attempt['entry'], $attempt['language'], $attempt['source_hash'])) {
                    return 'pending:A translation for this entry is already in progress. Please reload in a moment.';
                }
                if (empty($policyCheck['is_admin'])) {
                    $hourly = (int)($policyCheck['user_hourly_limit'] ?? 0);
                    if ($hourly > 0 && $this->countActorAttempts($attempt['actor'], '-1 hour') >= $hourly) {
                        return "limit:Hourly translation limit ({$hourly}/hour) reached. Please try again later.";
                    }
                    $daily = (int)($policyCheck['user_daily_limit'] ?? 0);
                    if ($daily > 0 && $this->countActorAttempts($attempt['actor'], '-1 day') >= $daily) {
                        return "limit:Daily translation limit ({$daily}/day) reached. Please try again tomorrow.";
                    }
                    $rpm = (int)($policyCheck['global_rpm_limit'] ?? 0);
                    if ($rpm > 0 && $this->countGlobalAttempts('-1 minute') >= $rpm) {
                        return 'limit:The translation service is busy right now. Please try again in a minute.';
                    }
                    $maxPending = (int)($policyCheck['global_max_pending'] ?? 0);
                    if ($maxPending > 0 && $this->countActivePending(90) >= $maxPending) {
                        return 'limit:Too many translations are running concurrently. Please try again shortly.';
                    }
                }
            }
            $started = $this->db->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
            if ($limit !== null) {
                $spend = $this->profileSpend($attempt['profile'], $started);
                if ($spend['used'] + $spend['held'] + $hold > $limit) return false;
            }
            $this->query(
                'INSERT INTO attempts (request_key, entry, source_hash, language, profile, model, prompt_version, actor,
                 book, provider, input_rate_micros, output_rate_micros, character_rate_micros, held_micros, started_at)
                 VALUES (:request_key, :entry, :source_hash, :language, :profile, :model, :prompt_version, :actor,
                 :book, :provider, :input_rate_micros, :output_rate_micros, :character_rate_micros, :held_micros, :started_at)',
                $attempt + ['held_micros' => $hold, 'started_at' => $started]
            );
            return (int)$this->db->lastInsertId();
        });
    }

    public function finish(
        int $id, string $state, int $elapsed, array $usage, ?int $cost, string $layout, ?array $translation, ?string $errorMessage = null
    ): void {
        $this->query(
            'UPDATE attempts SET state = ?, elapsed_ms = ?, input_tokens = ?, output_tokens = ?,
             billed_characters = ?, estimated_micros = ?, held_micros = CASE WHEN ? THEN 0 ELSE held_micros END,
             layout_hash = ?, translation = ?, error_message = ? WHERE id = ?',
            [$state, $elapsed, $usage['input_tokens'] ?? null, $usage['output_tokens'] ?? null,
                $usage['billed_characters'] ?? null, $cost, (int)($cost !== null), $layout,
                $translation === null ? null : json_encode($translation, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $errorMessage !== null && $errorMessage !== '' ? mb_substr($errorMessage, 0, 500, 'UTF-8') : null, $id]
        );
    }

    public function publish(string $entry, string $hash, string $language, int $candidate, string $layout): bool
    {
        $write = $this->query(
            "INSERT INTO defaults (entry, language, source_hash, attempt)
             SELECT entry, language, source_hash, id FROM attempts
             WHERE entry = ? AND source_hash = ? AND language = ? AND id = ? AND layout_hash = ? AND state = 'success'
             ON CONFLICT (entry, language, source_hash) DO UPDATE SET attempt = excluded.attempt",
            [$entry, $hash, $language, $candidate, $layout]
        );
        return $write->rowCount() === 1;
    }

    /** Batch-load default translations for a list of entry IDs in one query (avoids N+1 in list views). */
    public function defaultsForEntries(array $entries, string $language): array
    {
        if (!$entries) return [];
        $placeholders = implode(',', array_fill(0, count($entries), '?'));
        $params = array_merge($entries, [$language]);
        $rows = $this->query(
            "SELECT a.* FROM defaults AS d JOIN attempts AS a ON a.id = d.attempt
             WHERE d.entry IN ($placeholders) AND d.language = ?
             ORDER BY a.id DESC",
            $params
        )->fetchAll(PDO::FETCH_ASSOC);
        $byEntry = [];
        foreach ($rows as $row) {
            $byEntry[$row['entry']][$row['source_hash']] = $row;
        }
        return $byEntry;
    }

    public function defaults(string $entry, string $language, string $hash): ?array
    {
        $row = $this->query(
            'SELECT a.* FROM defaults AS d JOIN attempts AS a ON a.id = d.attempt
             WHERE d.entry = ? AND d.language = ? ORDER BY (d.source_hash = ?) DESC LIMIT 1',
            [$entry, $language, $hash]
        )->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function countView(int $candidate): void
    {
        $this->query('UPDATE attempts SET views = views + 1 WHERE id = ?', [$candidate]);
    }

    public function candidates(string $entry): array
    {
        return $this->query(
            "SELECT a.*, d.attempt IS NOT NULL AS is_default FROM attempts AS a
             LEFT JOIN defaults AS d ON a.id = d.attempt
             WHERE a.entry = ? AND a.state = 'success' ORDER BY a.id DESC",
            [$entry]
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function history(array $filters, ?int $limit = 100): iterable
    {
        $where = [];
        $params = [];
        if (!empty($filters['month'])) {
            $where[] = "started_at >= date(?) AND started_at < date(?, '+1 month')";
            $params[] = $filters['month'] . '-01';
            $params[] = $filters['month'] . '-01';
        }
        if (!empty($filters['failures_only'])) {
            $where[] = "state <> 'success'";
        }
        foreach (['profile', 'model', 'book'] as $field) {
            if (($filters[$field] ?? '') === '') continue;
            $where[] = "$field = ?";
            $params[] = $filters[$field];
        }
        $sql = 'SELECT id, entry, language, actor, profile, model, started_at, state, elapsed_ms, input_tokens,
                output_tokens, views, provider, book, billed_characters, estimated_micros, held_micros,
                input_rate_micros, output_rate_micros, character_rate_micros, error_message FROM attempts';
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY started_at DESC, id DESC';
        if ($limit !== null) $sql .= ' LIMIT ' . max(1, $limit);
        $rows = $this->query($sql, $params);
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) yield $row;
    }

    public function historyOptions(): array
    {
        $options = [];
        if (!empty($filters['failures_only'])) {
            $where[] = "state <> 'success'";
        }
        foreach (['profile', 'model', 'book'] as $field) {
            $options[$field] = $this->db->query("SELECT DISTINCT $field FROM attempts WHERE $field <> '' ORDER BY $field")
                ->fetchAll(PDO::FETCH_COLUMN);
        }
        return $options;
    }

    public function profileSpend(string $profile, string $date = 'now'): array
    {
        return $this->query(
            "SELECT COALESCE(SUM(estimated_micros), 0) AS used, COALESCE(SUM(held_micros), 0) AS held
             FROM attempts WHERE profile = ? AND started_at >= date(?, 'start of month')
             AND started_at < date(?, 'start of month', '+1 month')",
            [$profile, $date, $date]
        )->fetch(PDO::FETCH_ASSOC);
    }

    public function monthUsage(): array
    {
        return $this->query(
            "SELECT profile, model, provider, COUNT(*) AS attempts, SUM(state = 'success') AS successes,
             SUM(state = 'failed') AS failures, SUM(CASE WHEN provider = 'google' THEN billed_characters IS NULL
                 ELSE input_tokens IS NULL OR output_tokens IS NULL END) AS unconfirmed,
             SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens, SUM(billed_characters) AS billed_characters,
             SUM(estimated_micros) AS estimated_micros, SUM(held_micros) AS held_micros
             FROM attempts WHERE started_at >= date('now', 'start of month')
             GROUP BY profile, model, provider ORDER BY profile, model, provider",
            []
        )->fetchAll(PDO::FETCH_ASSOC);
    }
}
