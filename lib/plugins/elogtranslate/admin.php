<?php

use dokuwiki\Extension\AdminPlugin;

class admin_plugin_elogtranslate extends AdminPlugin
{
    private const STATUS_PAGE_SIZE = 50;
    private const TABS = ['overview', 'activity', 'translations'];

    public function getMenuText($language)
    {
        return $language === 'ko' ? 'ELOG 번역' : 'ELOG Translation';
    }

    public function handle()
    {
        global $ID, $INPUT;
        if (!auth_isadmin()) return;

        if ($INPUT->server->str('REQUEST_METHOD') === 'GET' && $INPUT->get->bool('translation_csv')) {
            require_once DOKU_INC . 'lib/tpl/elog/elog_functions.php';
            $plugin = plugin_load('helper', 'elogtranslate');
            $this->sendCsv($plugin->store()->history($this->usageFilters($INPUT), null));
        }

        if ($INPUT->server->str('REQUEST_METHOD') !== 'POST') return;
        $post = $INPUT->post;
        $operation = $post->str('operation');
        $allowedOps = [
            'generate', 'publish',
            'register_profile', 'update_profile', 'delete_profile',
            'set_role', 'toggle_profile', 'test_profile',
            'save_policy', 'toggle_user_access', 'save_batch', 'run_batch_now',
        ];
        if (!in_array($operation, $allowedOps, true)) return;
        $actor = $INPUT->server->str('REMOTE_USER');
        if ($actor === '' || !checkSecurityToken($post->str('sectok'))) return;

        $plugin = plugin_load('helper', 'elogtranslate');
        $entry = $post->str('entry');
        $tab = $this->normalizeTab($post->str('tab'));
        if ($tab === '') {
            $tab = in_array($operation, ['generate', 'publish'], true) ? 'translations' : 'overview';
        }
        $language = $post->str('language');
        $sourceHash = $post->str('source_hash');

        try {
            $msgLevel = 1;
            if ($operation === 'generate') {
                $notice = $plugin->generate(
                    $entry,
                    $language,
                    $post->str('profile'),
                    $post->str('request_key'),
                    $sourceHash,
                    $actor,
                    $post->bool('auto_publish')
                );
            } elseif ($operation === 'publish') {
                $plugin->publish($entry, $language, $post->int('candidate'), $sourceHash);
                $notice = 'Default translation updated.';
            } elseif ($operation === 'register_profile' || $operation === 'update_profile') {
                $plugin->saveProfile([
                    'profile_id' => $post->str('profile_id'),
                    'provider_type' => $post->str('provider_type'),
                    'profile_url' => $post->str('profile_url'),
                    'profile_model' => $post->str('profile_model'),
                    'api_key' => $post->str('api_key'),
                    'clear_api_key' => $post->bool('clear_api_key'),
                    'profile_books' => $post->arr('profile_books'),
                    'profile_role' => $post->str('profile_role'),
                    'enabled' => $operation === 'register_profile' ? true : $post->bool('enabled'),
                    'json_mode' => $post->bool('json_mode'),
                    'reasoning_effort' => $post->str('reasoning_effort'),
                    'max_output_tokens' => $post->str('max_output_tokens'),
                    'output_limit_field' => $post->str('output_limit_field'),
                    'input_usd_per_million' => $post->str('input_usd_per_million'),
                    'output_usd_per_million' => $post->str('output_usd_per_million'),
                    'character_usd_per_million' => $post->str('character_usd_per_million'),
                    'monthly_limit_usd' => $post->str('monthly_limit_usd'),
                ], $operation === 'update_profile');
                $notice = $operation === 'update_profile' ? 'Translation service updated.' : 'Translation service registered.';
            } elseif ($operation === 'delete_profile') {
                $plugin->deleteProfile($post->str('profile_id'));
                $notice = 'Translation service deleted.';
            } elseif ($operation === 'set_role') {
                $plugin->setProfileRole($post->str('profile_id'), $post->str('profile_role'));
                $notice = 'Translation service role updated.';
            } elseif ($operation === 'toggle_profile') {
                $plugin->toggleProfile($post->str('profile_id'));
                $notice = 'Translation service status updated.';
            } elseif ($operation === 'toggle_user_access') {
                $policy = $plugin->policy();
                $policy['allow_user_translate'] = empty($policy['allow_user_translate']) ? 1 : 0;
                $plugin->savePolicy($policy);
                $notice = !empty($policy['allow_user_translate'])
                    ? 'Signed-in user translation resumed.'
                    : 'Signed-in user translation paused (admin-only mode).';
            } elseif ($operation === 'save_policy') {
                $plugin->savePolicy([
                    'allow_user_translate' => $post->bool('allow_user_translate'),
                    'auto_translate' => $post->bool('auto_translate'),
                    'user_hourly_limit' => $post->str('user_hourly_limit'),
                    'user_daily_limit' => $post->str('user_daily_limit'),
                    'global_rpm_limit' => $post->str('global_rpm_limit'),
                    'global_max_pending' => $post->str('global_max_pending'),
                ]);
                $notice = 'Translation access and rate-limit settings updated.';
            } elseif ($operation === 'save_batch') {
                $plugin->saveBatchSettings([
                    'batch_enabled' => $post->bool('batch_enabled'),
                    'batch_languages' => $post->arr('batch_languages'),
                    'batch_profile' => $post->str('batch_profile'),
                    'batch_max_entries' => $post->str('batch_max_entries'),
                ]);
                $notice = 'Scheduled pre-translation settings updated.';
            } elseif ($operation === 'run_batch_now') {
                $plugin->startBatchNow();
                $notice = 'Pre-translation batch started in the background. Reload in a moment to see progress in Activity & Usage.';
            } else {
                [$ok, $detail] = $plugin->testProfile($post->str('profile_id'));
                $notice = $detail;
                $msgLevel = $ok ? 1 : -1;
            }

            msg($notice, $msgLevel);
            $query = ['do' => 'admin', 'page' => 'elogtranslate', 'tab' => $tab];
            if ($entry !== '') $query['entry'] = $entry;
            send_redirect(wl($entry !== '' ? $entry : $ID, $query, true, '&'));
        } catch (ElogTranslationProblem $problem) {
            msg($problem->getMessage(), -1);
        } catch (Throwable $error) {
            msg('The translation request could not be saved.', -1);
        }
    }

    public function html()
    {
        global $ID, $INPUT;
        if (!auth_isadmin()) return;
        $plugin = plugin_load('helper', 'elogtranslate');
        $entry = $INPUT->post->str('entry', $INPUT->get->str('entry'));
        $tab = $this->activeTab($INPUT, $entry);
        $languages = helper_plugin_elogtranslate::LANGUAGES;

        echo '<div class="elog-tr-root">';
        echo '<h1>' . hsc($this->getMenuText($GLOBALS['conf']['lang'])) . '</h1>';
        echo '<style>
            .elog-tr-root { max-width: 100%; min-width: 0; overflow-x: clip; color: var(--elog-body, inherit); }
            .elog-tr-tabs { display: flex; gap: .45rem; margin: 1rem 0 1.25rem; border-bottom: 1px solid var(--elog-line, #d7dce2); padding-bottom: .5rem; overflow-x: auto; -webkit-overflow-scrolling: touch; }
            .elog-tr-tabs a { flex: 0 0 auto; white-space: nowrap; padding: .45rem .85rem; border-radius: .35rem; text-decoration: none; border: 1px solid transparent; color: var(--elog-body, inherit); }
            .elog-tr-tabs a.is-active { font-weight: 600; border-color: var(--elog-selected, #1d5bbf); background: var(--elog-rail, #f5f7fa); color: var(--elog-selected, #1d5bbf); }
            .elog-tr-badge { display: inline-block; padding: .15rem .5rem; border-radius: .25rem; font-size: .78em; font-weight: 600; background: var(--elog-subtle, #e8eef6); color: var(--elog-ink, #1f2937); }
            .elog-tr-badge.primary { background: var(--elog-selected, #1d5bbf); color: var(--elog-selected-ink, #fff); }
            .elog-tr-badge.fallback { border: 1px solid var(--elog-selected, #1d5bbf); background: var(--elog-rail, #f8fafc); color: var(--elog-selected, #1d5bbf); }
            .elog-tr-badge.disabled { background: var(--elog-subtle, #f3f4f6); color: var(--elog-muted, #6b7280); }
            .elog-tr-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(11.5rem, 1fr)); gap: .75rem; margin: .75rem 0 1.25rem; }
            .elog-tr-stat { border: 1px solid var(--elog-line, #d7dce2); border-radius: var(--elog-radius, .5rem); padding: .75rem .9rem; background: var(--elog-paper, #fff); display: grid; gap: .25rem; }
            .elog-tr-stat-label { font-size: .78em; color: var(--elog-muted, #6b7280); }
            .elog-tr-stat-value { font-size: 1.25em; font-weight: 700; color: var(--elog-ink, inherit); }
            .elog-tr-stat-sub { font-size: .82em; color: var(--elog-muted, #6b7280); display: flex; flex-wrap: wrap; align-items: center; gap: .45rem; }
            .elog-tr-cards { display: grid; gap: .85rem; margin: 1rem 0 1.25rem; }
            .elog-tr-card { border: 1px solid var(--elog-line, #d7dce2); border-radius: var(--elog-radius, .55rem); padding: .9rem 1rem; background: var(--elog-paper, #fff); display: grid; gap: .7rem; min-width: 0; }
            .elog-tr-card-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; }
            .elog-tr-card-title { display: flex; flex-wrap: wrap; align-items: center; gap: .45rem; font-size: 1.02em; color: var(--elog-ink, inherit); }
            .elog-tr-card-meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: .45rem .9rem; font-size: .9em; margin: 0; }
            .elog-tr-card-meta dt { font-size: .78em; color: var(--elog-muted, #6b7280); margin: 0; }
            .elog-tr-card-meta dd { margin: 0; word-break: break-word; overflow-wrap: anywhere; color: var(--elog-body, inherit); }
            .elog-tr-card-actions { display: flex; flex-wrap: wrap; gap: .45rem; padding-top: .65rem; border-top: 1px solid var(--elog-line, #e5e7eb); }
            .elog-tr-card-actions form { display: inline-flex; margin: 0; }
            .elog-tr-btn { display: inline-flex; align-items: center; justify-content: center; min-height: 36px; padding: .35rem .72rem; border-radius: .35rem; border: 1px solid var(--elog-line, #cbd5e1); background: var(--elog-rail, #f8fafc); color: var(--elog-ink, inherit); font-size: .88em; line-height: 1.2; text-decoration: none; cursor: pointer; }
            .elog-tr-btn:hover { filter: brightness(0.95); }
            .elog-tr-btn-danger { color: #b91c1c; border-color: #f87171; background: rgba(239, 68, 68, .08); }
            .elog-tr-inline-form { display: flex; flex-wrap: wrap; align-items: end; gap: .6rem .8rem; margin: .75rem 0 1rem; max-width: 100%; }
            .elog-tr-inline-form label { display: grid; gap: .25rem; font-size: .92em; min-width: 0; }
            .elog-tr-inline-form label.inline-check { display: inline-flex; align-items: center; gap: .45rem; min-height: 36px; }
            .elog-tr-inline-form :is(input:not([type=checkbox]), select) { min-height: 36px; max-width: 100%; box-sizing: border-box; background: var(--elog-paper, #fff); color: var(--elog-ink, inherit); border: 1px solid var(--elog-line, #cbd5e1); border-radius: .35rem; padding: .25rem .5rem; }
            .elog-tr-inline-form button { min-height: 36px; padding: .35rem .8rem; }
            .elog-tr-policy-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr)); gap: .7rem .9rem; }
            .elog-tr-table-wrap { width: 100%; max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; border: 1px solid var(--elog-line, #d7dce2); border-radius: var(--elog-radius, .45rem); margin: .75rem 0 1rem; background: var(--elog-paper, #fff); }
            .elog-tr-table-wrap table { width: 100%; border-collapse: collapse; margin: 0; font-size: .88em; }
            .elog-tr-table-wrap th, .elog-tr-table-wrap td { padding: .5rem .65rem; border-bottom: 1px solid var(--elog-line, #e5e7eb); text-align: left; vertical-align: top; white-space: nowrap; }
            .elog-tr-table-wrap th { background: var(--elog-rail, #f8fafc); color: var(--elog-ink, inherit); font-weight: 600; }
            .elog-tr-table-wrap tr:last-child td { border-bottom: 0; }
            .translation-comparison-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1.25rem; }
            .translation-comparison-grid > article { min-width: 0; padding: 1rem; border: 1px solid var(--elog-line, #d7dce2); border-radius: var(--elog-radius, .5rem); background: var(--elog-paper, #fff); overflow-wrap: anywhere; }
            .translation-comparison-grid pre, .elog-tr-panel pre { overflow-x: auto; max-width: 100%; }
            .translation-profile-form { display: grid; gap: .75rem; max-width: 42rem; width: 100%; padding: .85rem 0; }
            .translation-profile-form label { display: grid; gap: .25rem; min-width: 0; }
            .translation-profile-form label.inline-check { display: flex; align-items: center; gap: .5rem; }
            .translation-profile-form :is(input:not([type=checkbox]), select) { min-width: 0; width: 100%; min-height: 36px; box-sizing: border-box; background: var(--elog-paper, #fff); color: var(--elog-ink, inherit); border: 1px solid var(--elog-line, #cbd5e1); border-radius: .35rem; padding: .25rem .5rem; }
            .translation-profile-form fieldset { border: 1px solid var(--elog-line, #d7dce2); border-radius: .4rem; padding: .75rem; min-width: 0; }
            .translation-profile-form .book-grid { display: flex; flex-wrap: wrap; gap: .5rem 1rem; }
            .translation-profile-form button { justify-self: start; min-height: 38px; padding: .4rem .95rem; }
            details.elog-tr-panel { border: 1px solid var(--elog-line, #d7dce2); border-radius: var(--elog-radius, .5rem); padding: .65rem .9rem; margin: .75rem 0; background: var(--elog-paper, #fff); max-width: 100%; overflow-wrap: anywhere; }
            details.elog-tr-panel > summary { cursor: pointer; font-weight: 600; padding: .2rem 0; color: var(--elog-ink, inherit); }
            @media (max-width: 760px) {
                .translation-comparison-grid { grid-template-columns: 1fr; }
                .elog-tr-inline-form { display: grid; grid-template-columns: minmax(0, 1fr); align-items: stretch; }
                .elog-tr-inline-form :is(input:not([type=checkbox]), select, button) { width: 100%; box-sizing: border-box; }
                .elog-tr-card-meta { grid-template-columns: minmax(0, 1fr); }
                .elog-tr-card-actions .elog-tr-btn { flex: 1 1 auto; }
                .translation-profile-form button { width: 100%; }
            }
        </style>';

        $this->renderTabs($ID, $entry, $tab);

        try {
            require_once DOKU_INC . 'lib/tpl/elog/elog_functions.php';
            if ($tab === 'overview') {
                $this->renderOverviewAndServices($plugin, $ID, $entry, $INPUT->get->str('edit_profile'));
            } elseif ($tab === 'activity') {
                $this->renderUsage($plugin, $this->usageFilters($INPUT), $entry);
            } else {
                $this->renderEntryTab($plugin, $ID, $entry, $languages, $INPUT);
                $this->renderTranslationStatus($plugin, $INPUT, $languages);
            }
        } catch (Throwable $error) {
            echo '<p class="error">Translation storage or source preview is unavailable.</p>';
        }
        echo '</div>';
    }

    private function normalizeTab(string $tab): string
    {
        return match ($tab) {
            'overview', 'profiles' => 'overview',
            'activity', 'usage' => 'activity',
            'translations', 'entry', 'status' => 'translations',
            default => '',
        };
    }

    private function activeTab($input, string $entry): string
    {
        $requested = $this->normalizeTab($input->get->str('tab'));
        if ($requested !== '') return $requested;
        if ($input->get->str('status_book') !== '' || $entry !== '') return 'translations';
        if ($input->get->str('usage_month') !== '' || $input->get->str('usage_profile') !== ''
            || $input->get->str('usage_model') !== '' || $input->get->str('usage_book') !== ''
            || $input->get->bool('failures_only')) {
            return 'activity';
        }
        return 'overview';
    }

    private function renderTabs(string $id, string $entry, string $active): void
    {
        $labels = [
            'overview' => 'Overview & Services',
            'activity' => 'Activity & Usage',
            'translations' => 'Translations',
        ];
        echo '<nav class="elog-tr-tabs" aria-label="Translation administration">';
        foreach ($labels as $key => $label) {
            $query = ['do' => 'admin', 'page' => 'elogtranslate', 'tab' => $key];
            if ($entry !== '') $query['entry'] = $entry;
            $class = $key === $active ? ' class="is-active"' : '';
            echo '<a' . $class . ' href="' . hsc(wl($id, $query, false, '&')) . '">' . hsc($label) . '</a>';
        }
        echo '</nav>';
    }

    private function field(string $name, string $value): void
    {
        echo '<input type="hidden" name="' . hsc($name) . '" value="' . hsc($value) . '">' . "\n";
    }

    private function renderOverviewAndServices($plugin, string $id, string $entry, string $editId): void
    {
        $stats = $plugin->store()->overviewStats();
        $policy = $plugin->policy();
        $rate = $stats['month_attempts'] > 0
            ? round(($stats['month_successes'] / $stats['month_attempts']) * 100, 1) . '%'
            : '—';
        $userAllowed = !empty($policy['allow_user_translate']);
        $failUrl = wl($id, ['do' => 'admin', 'page' => 'elogtranslate', 'tab' => 'activity', 'failures_only' => '1'], false, '&');

        echo '<section class="elog-tr-stats" aria-label="Translation overview">';
        echo '<div class="elog-tr-stat"><span class="elog-tr-stat-label">Today / This month (UTC)</span>'
            . '<span class="elog-tr-stat-value">' . $stats['today_attempts'] . ' / ' . $stats['month_attempts'] . '</span>'
            . '<span class="elog-tr-stat-sub">translation attempts</span></div>';
        echo '<div class="elog-tr-stat"><span class="elog-tr-stat-label">Monthly success rate</span>'
            . '<span class="elog-tr-stat-value">' . hsc($rate) . '</span>'
            . '<span class="elog-tr-stat-sub">' . $stats['month_failures'] . ' failures'
            . ($stats['month_failures'] > 0 ? ' · <a href="' . hsc($failUrl) . '">Inspect</a>' : '') . '</span></div>';
        echo '<div class="elog-tr-stat"><span class="elog-tr-stat-label">Estimated monthly cost</span>'
            . '<span class="elog-tr-stat-value">$' . hsc($this->money($stats['month_estimated_micros'])) . '</span>'
            . '<span class="elog-tr-stat-sub">USD (priced profiles)</span></div>';
        echo '<div class="elog-tr-stat"><span class="elog-tr-stat-label">Signed-in user translation</span>'
            . '<span class="elog-tr-stat-value">' . ($userAllowed ? 'Active' : 'Paused') . '</span>'
            . '<span class="elog-tr-stat-sub"><form method="post" action="' . hsc(wl($id, '', false, '&')) . '" style="margin:0">';
        $this->field('id', $id);
        $this->field('do', 'admin');
        $this->field('page', 'elogtranslate');
        $this->field('tab', 'overview');
        $this->field('operation', 'toggle_user_access');
        $this->field('sectok', getSecurityToken());
        echo '<button type="submit" class="elog-tr-btn">' . ($userAllowed ? 'Pause (Admin only)' : 'Resume') . '</button></form></span></div>';
        echo '</section>';

        echo '<h2 id="translation-services">Translation services</h2>';
        echo '<p>Configure OpenAI-compatible LLM endpoints as your primary translation service, and optionally add Google Cloud Translation as a fallback. '
            . 'Signed-in users can translate readable entries on demand using the Primary service (falling back automatically if Primary fails).</p>';

        $profiles = $plugin->profileList();
        if ($profiles) {
            echo '<div class="elog-tr-cards">';
            foreach ($profiles as $key => $profile) {
                $roleBadge = match ($profile['role']) {
                    'primary' => '<span class="elog-tr-badge primary">Primary</span>',
                    'fallback' => '<span class="elog-tr-badge fallback">Fallback</span>',
                    default => '<span class="elog-tr-badge disabled">Manual only</span>',
                };
                $statusBadge = $profile['enabled']
                    ? '<span class="elog-tr-badge">Enabled</span>'
                    : '<span class="elog-tr-badge disabled">Disabled</span>';
                $scope = $profile['books'] ? implode(', ', $profile['books']) : 'All logbooks';
                $opts = [];
                if ($profile['type'] === 'openai') {
                    $opts[] = !empty($profile['json_mode']) ? 'JSON mode' : 'Plain text';
                    if (!empty($profile['reasoning_effort'])) $opts[] = 'reasoning=' . $profile['reasoning_effort'];
                    if (!empty($profile['max_output_tokens'])) $opts[] = 'max_out=' . $profile['max_output_tokens'];
                }
                echo '<article class="elog-tr-card">';
                echo '<div class="elog-tr-card-head"><div class="elog-tr-card-title"><strong>' . hsc($key) . '</strong>'
                    . ($profile['source'] === 'config' ? ' <small>(config)</small>' : '')
                    . ' ' . $roleBadge . ' ' . $statusBadge . '</div></div>';
                echo '<dl class="elog-tr-card-meta">';
                echo '<div><dt>Service &amp; Model</dt><dd>'
                    . hsc(($profile['type'] === 'google' ? 'Google Cloud Translation' : 'OpenAI-compatible') . ' · ' . $profile['model']) . '</dd></div>';
                echo '<div><dt>Endpoint</dt><dd>' . hsc($profile['url']) . '</dd></div>';
                echo '<div><dt>Logbooks</dt><dd>' . hsc($scope) . '</dd></div>';
                if ($opts) echo '<div><dt>Options</dt><dd>' . hsc(implode(' · ', $opts)) . '</dd></div>';
                echo '</dl>';
                echo '<div class="elog-tr-card-actions">';
                $this->miniAction($id, $entry, 'test_profile', $key, 'Test');
                if ($profile['source'] === 'ui') {
                    if ($profile['role'] !== 'primary') $this->miniAction($id, $entry, 'set_role', $key, 'Set Primary', ['profile_role' => 'primary']);
                    if ($profile['role'] !== 'fallback') $this->miniAction($id, $entry, 'set_role', $key, 'Set Fallback', ['profile_role' => 'fallback']);
                    if ($profile['role'] !== 'none') $this->miniAction($id, $entry, 'set_role', $key, 'Set Manual', ['profile_role' => 'none']);
                    $editUrl = wl($id, ['do' => 'admin', 'page' => 'elogtranslate', 'tab' => 'profiles', 'edit_profile' => $key]
                        + ($entry !== '' ? ['entry' => $entry] : []), false, '&');
                    echo '<a class="elog-tr-btn" href="' . hsc($editUrl) . '">Edit</a>';
                    $this->miniAction($id, $entry, 'toggle_profile', $key, $profile['enabled'] ? 'Disable' : 'Enable');
                    $this->miniAction($id, $entry, 'delete_profile', $key, 'Delete', [], true);
                }
                echo '</div></article>';
            }
            echo '</div>';
        } else {
            echo '<p>No translation services are registered yet. Add an OpenAI-compatible endpoint below to get started.</p>';
        }

        $this->renderPolicyForm($plugin, $id, $entry);
        $this->renderBatchForm($plugin, $profiles, $id, $entry);

        $books = elog_get_logbooks();
        $allowlist = $plugin->allowedOpenAiEndpoints();

        if ($editId !== '' && isset($profiles[$editId]) && $profiles[$editId]['source'] === 'ui') {
            $editing = $profiles[$editId];
            $this->profileForm($id, $entry, $editing['type'], $books, $allowlist, $editId, $editing);
            return;
        }

        $hasPrimary = false;
        foreach ($profiles as $p) {
            if (($p['role'] ?? 'none') === 'primary') { $hasPrimary = true; break; }
        }
        $this->profileForm($id, $entry, 'openai', $books, $allowlist, null, null, !$hasPrimary);
        $this->profileForm($id, $entry, 'google', $books, null, null, null, false);
    }

    private function renderPolicyForm($plugin, string $id, string $entry): void
    {
        $policy = $plugin->policy();
        echo '<details class="elog-tr-panel"><summary>Access control &amp; rate limits (abuse protection)</summary>';
        echo '<form class="translation-profile-form" method="post" action="' . hsc(wl($id, '', false, '&')) . '">';
        $this->field('id', $id);
        $this->field('do', 'admin');
        $this->field('page', 'elogtranslate');
        $this->field('tab', 'profiles');
        if ($entry !== '') $this->field('entry', $entry);
        $this->field('operation', 'save_policy');
        $this->field('sectok', getSecurityToken());
        echo '<label class="inline-check"><input type="checkbox" name="allow_user_translate" value="1"'
            . (!empty($policy['allow_user_translate']) ? ' checked' : '') . '> Allow signed-in users to request translations (uncheck for admin-only emergency pause)</label>';
        echo '<label class="inline-check"><input type="checkbox" name="auto_translate" value="1"'
            . (!empty($policy['auto_translate']) ? ' checked' : '') . '> Auto-translate untranslated entries for signed-in users when viewing in another language</label>';
        echo '<div class="elog-tr-policy-grid">';
        echo '<label>Per-user hourly limit (0 = unlimited) <input type="number" name="user_hourly_limit" min="0" max="10000" value="' . (int)$policy['user_hourly_limit'] . '" required></label>';
        echo '<label>Per-user daily limit (0 = unlimited) <input type="number" name="user_daily_limit" min="0" max="100000" value="' . (int)$policy['user_daily_limit'] . '" required></label>';
        echo '<label>Global requests / minute (0 = unlimited) <input type="number" name="global_rpm_limit" min="0" max="1000" value="' . (int)$policy['global_rpm_limit'] . '" required></label>';
        echo '<label>Max concurrent running jobs (0 = unlimited) <input type="number" name="global_max_pending" min="0" max="50" value="' . (int)$policy['global_max_pending'] . '" required></label>';
        echo '</div><button type="submit">Save limits</button></form></details>';
    }

    private function renderBatchForm($plugin, array $profiles, string $id, string $entry): void
    {
        $batch = $plugin->batchSettings();
        $last = $batch['last_run'];
        $running = $plugin->isBatchRunning();
        echo '<details class="elog-tr-panel"><summary>Scheduled pre-translation (idle-time batch)'
            . ($running ? ' <span class="elog-tr-badge primary">Running now</span>' : '') . '</summary>';
        echo '<p>Run <code>lib/plugins/elogtranslate/cli.php</code> via cron or systemd timer during idle hours, or trigger a background run immediately below. '
            . 'Batch jobs use only the selected profile (never paid fallbacks) and automatically yield whenever a signed-in user requests a translation.</p>';
        if (is_array($last)) {
            echo '<p><strong>Last run:</strong> ' . hsc((string)($last['finished_at'] ?? '—')) . ' UTC'
                . ' · profile <code>' . hsc((string)($last['profile'] ?? '—')) . '</code>'
                . ' · succeeded ' . (int)($last['succeeded'] ?? 0)
                . ' / failed ' . (int)($last['failed'] ?? 0)
                . ' / skipped ' . (int)($last['skipped'] ?? 0)
                . ' · reason: ' . hsc((string)($last['stopped_reason'] ?? '—')) . '</p>';
        }
        echo '<form class="elog-tr-inline-form" method="post" action="' . hsc(wl($id, '', false, '&')) . '">';
        $this->field('id', $id);
        $this->field('do', 'admin');
        $this->field('page', 'elogtranslate');
        $this->field('tab', 'overview');
        if ($entry !== '') $this->field('entry', $entry);
        $this->field('operation', 'run_batch_now');
        $this->field('sectok', getSecurityToken());
        echo '<button type="submit" class="elog-tr-btn"' . ($running ? ' disabled' : '') . '>'
            . ($running ? 'Batch running in background...' : 'Run batch now') . '</button></form>';
        echo '<form class="translation-profile-form" method="post" action="' . hsc(wl($id, '', false, '&')) . '">';
        $this->field('id', $id);
        $this->field('do', 'admin');
        $this->field('page', 'elogtranslate');
        $this->field('tab', 'overview');
        if ($entry !== '') $this->field('entry', $entry);
        $this->field('operation', 'save_batch');
        $this->field('sectok', getSecurityToken());
        echo '<label class="inline-check"><input type="checkbox" name="batch_enabled" value="1"'
            . (!empty($batch['enabled']) ? ' checked' : '') . '> Enable scheduled pre-translation</label>';
        echo '<fieldset><legend>Target languages</legend><div class="book-grid">';
        foreach (helper_plugin_elogtranslate::LANGUAGES as $code => $label) {
            $checked = in_array($code, $batch['languages'], true) ? ' checked' : '';
            echo '<label class="inline-check"><input type="checkbox" name="batch_languages[]" value="' . hsc($code) . '"' . $checked . '> ' . hsc($label) . '</label>';
        }
        echo '</div></fieldset>';
        echo '<label>Profile (no fallback used) <select name="batch_profile">';
        echo '<option value=""' . ($batch['profile'] === '' ? ' selected' : '') . '>Primary profile (automatic)</option>';
        foreach ($profiles as $pKey => $pInfo) {
            if (empty($pInfo['enabled'])) continue;
            echo '<option value="' . hsc($pKey) . '"' . ($batch['profile'] === $pKey ? ' selected' : '') . '>'
                . hsc($pKey . ' · ' . $pInfo['model']) . '</option>';
        }
        echo '</select></label>';
        echo '<label>Max translations per run (1–1000) <input type="number" name="batch_max_entries" min="1" max="1000" value="' . (int)$batch['max_entries'] . '" required></label>';
        echo '<button type="submit">Save schedule settings</button></form></details>';
    }

    private function miniAction(
        string $id, string $entry, string $operation, string $profileId, string $label, array $extra = [], bool $confirm = false
    ): void {
        $onsubmit = $confirm ? ' onsubmit="return confirm(\'Delete this translation profile?\')"' : '';
        echo '<form method="post" action="' . hsc(wl($id, '', false, '&')) . '"' . $onsubmit . '>';
        $this->field('id', $id);
        $this->field('do', 'admin');
        $this->field('page', 'elogtranslate');
        $this->field('tab', 'profiles');
        if ($entry !== '') $this->field('entry', $entry);
        $this->field('operation', $operation);
        $this->field('profile_id', $profileId);
        $this->field('sectok', getSecurityToken());
        foreach ($extra as $k => $v) $this->field($k, $v);
        $btnClass = $confirm ? 'elog-tr-btn elog-tr-btn-danger' : 'elog-tr-btn';
        echo '<button type="submit" class="' . $btnClass . '">' . hsc($label) . '</button></form>';
    }

    private function profileForm(
        string $id, string $entry, string $type, array $books, ?array $allowlist, ?string $editId, ?array $existing, bool $suggestPrimary = false
    ): void {
        $google = $type === 'google';
        $isUpdate = $editId !== null && $existing !== null;
        if ($isUpdate) {
            $title = 'Edit profile: ' . $editId;
            $open = ' open';
        } else {
            $title = $google ? 'Add Google Cloud Translation (Fallback)' : 'Add an OpenAI-compatible endpoint & model';
            $open = $google ? '' : ' open';
        }

        echo '<details class="elog-tr-panel"' . $open . '><summary>' . hsc($title) . '</summary>';
        echo '<form class="translation-profile-form" method="post" action="' . hsc(wl($id, '', false, '&')) . '" autocomplete="off">';
        $this->field('id', $id);
        $this->field('do', 'admin');
        $this->field('page', 'elogtranslate');
        $this->field('tab', 'profiles');
        if ($entry !== '') $this->field('entry', $entry);
        $this->field('operation', $isUpdate ? 'update_profile' : 'register_profile');
        $this->field('provider_type', $type);
        $this->field('sectok', getSecurityToken());

        if ($isUpdate) {
            $this->field('profile_id', $editId);
            echo '<p><strong>Profile ID:</strong> ' . hsc($editId) . '</p>';
        } else {
            echo '<label>Profile ID <input name="profile_id" placeholder="' . ($google ? 'google-fallback' : 'openai-main')
                . '" pattern="[A-Za-z0-9][A-Za-z0-9_\\-]{0,47}" maxlength="48" required></label>';
        }

        if (!$google) {
            $currentUrl = $existing['url'] ?? '';
            if ($allowlist !== null) {
                echo '<label>Endpoint Base URL (server allowlist active) <select name="profile_url" required>';
                foreach ($allowlist as $url) {
                    echo '<option value="' . hsc($url) . '"' . ($currentUrl === $url ? ' selected' : '') . '>' . hsc($url) . '</option>';
                }
                echo '</select></label>';
            } else {
                echo '<label>Endpoint Base URL (without /chat/completions) <input type="url" name="profile_url"'
                    . ' placeholder="https://api.openai.com/v1 or http://host.docker.internal:11434/v1"'
                    . ' value="' . hsc($currentUrl) . '" maxlength="512" required></label>';
            }
            echo '<label>Model ID <input name="profile_model" placeholder="gpt-4o-mini, qwen2.5:14b, ..." value="'
                . hsc($existing['model'] ?? '') . '" maxlength="256" required></label>';
        }

        $apiKeyLabel = $google ? 'Google Cloud API key' : 'API key (optional for local servers)';
        if ($isUpdate && !empty($existing['has_api_key'])) {
            $apiKeyLabel .= ' — leave blank to keep existing key';
        }
        echo '<label>' . hsc($apiKeyLabel)
            . ' <input type="password" name="api_key" maxlength="512" autocomplete="new-password"'
            . ($google && !$isUpdate ? ' required' : '') . '></label>';
        if ($isUpdate && !$google && !empty($existing['has_api_key'])) {
            echo '<label class="inline-check"><input type="checkbox" name="clear_api_key" value="1"> Remove stored API key</label>';
        }

        $selectedRole = $existing['role'] ?? ($google ? 'fallback' : ($suggestPrimary ? 'primary' : 'none'));
        echo '<label>Role <select name="profile_role">';
        $roles = [
            'primary' => 'Primary (default for on-demand translations)',
            'fallback' => 'Fallback (used automatically if Primary fails)',
            'none' => 'Manual only (admin selection)',
        ];
        foreach ($roles as $roleKey => $roleLabel) {
            echo '<option value="' . hsc($roleKey) . '"' . ($selectedRole === $roleKey ? ' selected' : '') . '>' . hsc($roleLabel) . '</option>';
        }
        echo '</select></label>';

        if ($isUpdate) {
            echo '<label class="inline-check"><input type="checkbox" name="enabled" value="1"'
                . (!empty($existing['enabled']) ? ' checked' : '') . '> Enabled</label>';
        }

        if (!$google) {
            echo '<label class="inline-check"><input type="checkbox" name="json_mode" value="1"'
                . (!empty($existing['json_mode']) ? ' checked' : '') . '> Send response_format: json_object (disable if your endpoint rejects it)</label>';
            $currentReasoning = $existing['reasoning_effort'] ?? '';
            echo '<label>Reasoning effort (optional — set "none" or "low" for faster translation on thinking models) <select name="reasoning_effort">';
            $efforts = [
                '' => 'Default (not sent)',
                'none' => 'none (disable thinking)',
                'minimal' => 'minimal',
                'low' => 'low',
                'medium' => 'medium',
                'high' => 'high',
            ];
            foreach ($efforts as $effortKey => $effortLabel) {
                echo '<option value="' . hsc($effortKey) . '"' . ($currentReasoning === $effortKey ? ' selected' : '') . '>' . hsc($effortLabel) . '</option>';
            }
            echo '</select></label>';
            echo '<label>Max output tokens (optional) <input type="number" name="max_output_tokens" min="1" max="131072" placeholder="Leave blank for server default" value="'
                . hsc((string)($existing['max_output_tokens'] ?? '')) . '"></label>';
            $limitField = $existing['output_limit_field'] ?? 'max_tokens';
            echo '<label>Output token parameter <select name="output_limit_field">'
                . '<option value="max_tokens"' . ($limitField === 'max_tokens' ? ' selected' : '') . '>max_tokens (standard)</option>'
                . '<option value="max_completion_tokens"' . ($limitField === 'max_completion_tokens' ? ' selected' : '') . '>max_completion_tokens (reasoning models)</option>'
                . '</select></label>';
        }

        echo '<fieldset><legend>Allowed logbooks (optional — leaving all unchecked applies to ALL logbooks, including private ones)</legend>';
        if ($books) {
            $selectedBooks = $existing['books'] ?? [];
            echo '<div class="book-grid">';
            foreach ($books as $book) {
                $checked = in_array($book, $selectedBooks, true) ? ' checked' : '';
                echo '<label class="inline-check"><input type="checkbox" name="profile_books[]" value="' . hsc($book) . '"' . $checked . '> ' . hsc($book) . '</label>';
            }
            echo '</div>';
        } else {
            echo '<p>Applies to all logbooks.</p>';
        }
        echo '</fieldset>';

        echo '<fieldset><legend>Cost tracking & monthly limit (optional)</legend>';
        if ($google) {
            $this->priceField('character_usd_per_million', 'USD per million source characters', $existing['character_usd_per_million'] ?? '');
        } else {
            $this->priceField('input_usd_per_million', 'USD per million input tokens', $existing['input_usd_per_million'] ?? '');
            $this->priceField('output_usd_per_million', 'USD per million output tokens', $existing['output_usd_per_million'] ?? '');
        }
        $this->priceField('monthly_limit_usd', 'Monthly limit (USD, requires pricing above)', $existing['monthly_limit_usd'] ?? '');
        echo '</fieldset>';

        echo '<button type="submit">' . ($isUpdate ? 'Update profile' : 'Save profile') . '</button>';
        if ($isUpdate) {
            $cancelUrl = wl($id, ['do' => 'admin', 'page' => 'elogtranslate', 'tab' => 'profiles']
                + ($entry !== '' ? ['entry' => $entry] : []), false, '&');
            echo ' <a href="' . hsc($cancelUrl) . '">Cancel</a>';
        }
        echo '</form></details>';
    }

    private function priceField(string $name, string $label, string $value = ''): void
    {
        echo '<label>' . hsc($label) . ' <input name="' . hsc($name) . '" inputmode="decimal" maxlength="14"'
            . ' pattern="[0-9]+(\\.[0-9]{1,6})?" value="' . hsc($value) . '"></label>';
    }

    private function renderEntryTab($plugin, string $id, string $entry, array $languages, $input): void
    {
        echo '<form class="elog-tr-inline-form" method="get" action="' . hsc(wl($id, '', false, '&')) . '">';
        $this->field('id', $id);
        $this->field('do', 'admin');
        $this->field('page', 'elogtranslate');
        $this->field('tab', 'entry');
        echo '<label>Log entry <input name="entry" placeholder="demo:1" value="' . hsc($entry) . '" required></label> ';
        echo '<button type="submit">Manage translations</button></form>';

        if ($entry === '') return;
        if (!$plugin->canManage($entry)) {
            echo '<p>This log entry is unavailable.</p>';
            return;
        }
        $source = $plugin->manageSource($entry);
        echo '<h2><a href="' . hsc(wl($entry, '', false, '&')) . '">' . hsc($source->title) . '</a></h2>';
        $this->generationForm($entry, $source, $languages, $plugin->profiles($entry));
        $this->renderCandidates(
            $entry, $source, $languages, $plugin->store()->candidates($entry), $input->get->str('compare')
        );
    }

    private function startMutation(string $entry, string $operation, ElogTranslationDocument $source, string $class = ''): void
    {
        $cls = $class !== '' ? ' class="' . hsc($class) . '"' : '';
        echo '<form' . $cls . ' method="post" action="' . hsc(wl($entry, '', false, '&')) . '">' . "\n";
        $this->field('id', $entry);
        $this->field('do', 'admin');
        $this->field('page', 'elogtranslate');
        $this->field('tab', 'entry');
        $this->field('entry', $entry);
        $this->field('operation', $operation);
        $this->field('sectok', getSecurityToken());
        $this->field('source_hash', $source->hash);
    }

    private function generationForm(string $entry, ElogTranslationDocument $source, array $languages, array $profiles): void
    {
        if (!$profiles) {
            echo '<p>No active translation service is configured for this logbook.</p>';
            return;
        }
        $this->startMutation($entry, 'generate', $source, 'elog-tr-inline-form');
        $this->field('request_key', bin2hex(random_bytes(16)));
        echo '<label>Translation language <select name="language">';
        foreach ($languages as $code => $label) echo '<option value="' . hsc($code) . '">' . hsc($label) . '</option>';
        echo '</select></label> <label>Service <select name="profile">';
        foreach ($profiles as $key => $profile) {
            $tag = $profile['role'] === 'primary' ? ' [Primary]' : ($profile['role'] === 'fallback' ? ' [Fallback]' : '');
            $selected = $profile['role'] === 'primary' ? ' selected' : '';
            echo '<option value="' . hsc($key) . '"' . $selected . '>' . hsc($key . ' · ' . $profile['model'] . $tag) . '</option>';
        }
        echo '</select></label> ';
        echo '<label class="inline-check"><input type="checkbox" name="auto_publish" value="1"> Publish as default immediately</label> ';
        echo '<button type="submit" class="elog-tr-btn">Generate candidate</button></form>';
    }

    private function renderCandidates(string $entry, ElogTranslationDocument $source, array $languages, array $candidates, string $compare): void
    {
        echo '<h2>Translations</h2><details class="elog-tr-panel"><summary>Original</summary><pre>' . hsc($source->body) . '</pre></details>';
        foreach ($languages as $code => $label) {
            echo '<h3>' . hsc($label) . '</h3>';
            $rows = array_filter($candidates, static fn ($row) => $row['language'] === $code);
            $defaultRow = null;
            foreach ($rows as $row) {
                if ($row['is_default'] && $row['source_hash'] === $source->hash && $row['layout_hash'] === $source->layout()) {
                    $defaultRow = $row;
                }
            }
            $state = !$defaultRow ? 'No current published translation.' : 'Published candidate #' . $defaultRow['id'] . '.';
            if (!$defaultRow && array_filter($rows, static fn ($row) => !empty($row['is_default']))) {
                $state = 'Published translation needs an update.';
            }
            echo '<p>' . hsc($state) . '</p>';

            $selected = null;
            foreach ($rows as $row) {
                if ((string)$row['id'] === $compare && $row['source_hash'] === $source->hash
                    && $row['layout_hash'] === $source->layout()) $selected = $row;
            }
            if ($selected) $this->renderCandidateComparison($entry, $source, $code, $defaultRow, $selected);

            foreach ($rows as $row) {
                $translation = json_decode($row['translation'], true, 512, JSON_THROW_ON_ERROR);
                $current = $row['source_hash'] === $source->hash && $row['layout_hash'] === $source->layout();
                $status = !$current ? 'Outdated' : ($row['is_default'] ? 'Default' : 'Candidate');
                echo '<details class="elog-tr-panel"><summary>' . hsc($status . ' #' . $row['id'] . ' · ' . $translation['title']) . '</summary>';
                echo '<p>' . hsc($row['profile'] . ' · ' . $row['model'] . ' · ' . $row['started_at'] . ' UTC · Prompt v' . $row['prompt_version']) . '</p>';
                if ($current) {
                    if (!$row['is_default']) {
                        echo '<a href="' . hsc(wl($entry, ['do' => 'admin', 'page' => 'elogtranslate', 'tab' => 'entry', 'entry' => $entry,
                            'compare' => $row['id']], false, '&')) . '">Compare with the published translation</a>';
                    }
                    echo $source->render($translation);
                    if (!$row['is_default']) {
                        $this->startMutation($entry, 'publish', $source);
                        $this->field('language', $code);
                        echo '<button type="submit" name="candidate" value="' . (int)$row['id'] . '">Set as default</button></form>';
                    }
                } else {
                    echo '<pre>' . hsc(implode("\n", $translation['body'])) . '</pre>';
                }
                echo '</details>';
            }
        }
    }

    private function renderCandidateComparison(string $entry, ElogTranslationDocument $source, string $language, ?array $published, array $candidate): void
    {
        $selected = json_decode($candidate['translation'], true, 512, JSON_THROW_ON_ERROR);
        echo '<section class="translation-comparison"><h4>Published translation and candidate #' . (int)$candidate['id'] . '</h4>';
        echo '<div class="translation-comparison-grid"><article><h5>Current default</h5>';
        if ($published) {
            $current = json_decode($published['translation'], true, 512, JSON_THROW_ON_ERROR);
            echo '<h6>' . hsc($current['title']) . '</h6>' . $source->render($current);
        } else {
            echo '<p>No current translation is published for this source and language.</p>';
        }
        echo '</article><article><h5>Candidate</h5><h6>' . hsc($selected['title']) . '</h6>' . $source->render($selected);
        if (!$candidate['is_default']) {
            $this->startMutation($entry, 'publish', $source);
            $this->field('language', $language);
            echo '<button type="submit" name="candidate" value="' . (int)$candidate['id'] . '">Set as default</button></form>';
        }
        echo '</article></div></section>';
    }

    private function usageFilters($input): array
    {
        $filters = [];
        $month = $input->get->str('usage_month');
        if ($month !== '') $filters['month'] = preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])\z/', $month) ? $month : 'invalid-month';
        $profile = $input->get->str('usage_profile');
        if ($profile !== '') $filters['profile'] = $profile;
        $model = $input->get->str('usage_model');
        if ($model !== '') $filters['model'] = $model;
        $book = $input->get->str('usage_book');
        if ($book !== '') $filters['book'] = $book;
        if ($input->get->bool('failures_only')) $filters['failures_only'] = true;
        return $filters;
    }

    private function renderUsage($plugin, array $filters, string $entry): void
    {
        echo '<h2>This month, UTC</h2>';
        $summary = [];
        $store = $plugin->store();
        $budgets = $plugin->budgetProfiles();
        $monthlyRows = $store->monthUsage();
        $usedProfiles = [];
        foreach ($monthlyRows as $row) $usedProfiles[$row['profile']][$row['provider']][$row['model']] = true;
        foreach ($budgets as $profile => $budget) {
            if (!isset($usedProfiles[$profile][$budget['type']][$budget['model']])) {
                $monthlyRows[] = [
                    'profile' => $profile, 'model' => $budget['model'], 'attempts' => 0, 'successes' => 0,
                    'failures' => 0, 'unconfirmed' => 0, 'input_tokens' => null, 'output_tokens' => null,
                    'billed_characters' => $budget['type'] === 'google' ? 0 : null, 'estimated_micros' => 0, 'held_micros' => 0,
                    'provider' => $budget['type'],
                ];
            }
        }
        $remaining = [];
        foreach ($monthlyRows as $row) {
            $key = $row['profile'];
            $limit = $budgets[$key]['monthly_limit_micros'] ?? null;
            if ($limit !== null && !isset($remaining[$key])) {
                $spend = $store->profileSpend($key);
                $remaining[$key] = $this->money(max(0, $limit - $spend['used'] - $spend['held']));
            }
            $summary[] = [$row['profile'], $row['model'], $row['attempts'], $row['successes'], $row['failures'],
                $row['unconfirmed'], $row['input_tokens'], $row['output_tokens'], $row['billed_characters'],
                $this->money($row['estimated_micros']), $remaining[$key] ?? 'No limit',
                $row['provider']];
        }
        $this->table(['Service', 'Model', 'Attempts', 'Successes', 'Failures', 'Usage unconfirmed',
            'Input tokens', 'Output tokens', 'Billed characters', 'Estimated USD', 'Limit remaining USD', 'Provider'], $summary);

        echo '<h2>This month by user (UTC)</h2>';
        $actorRows = [];
        foreach ($store->monthActorUsage() as $row) {
            $actorRows[] = [
                $row['actor'], $row['attempts'], $row['successes'], $row['failures'],
                $row['input_tokens'], $row['output_tokens'], $this->money($row['estimated_micros']),
            ];
        }
        $this->table(['User', 'Attempts', 'Successes', 'Failures', 'Input tokens', 'Output tokens', 'Estimated USD'], $actorRows);

        $history = $plugin->store()->history($filters, 100);
        echo '<h2>Generation history</h2><form class="elog-tr-inline-form" method="get" action="' . hsc(wl($GLOBALS['ID'], '', false, '&')) . '">';
        $this->field('id', $GLOBALS['ID']);
        $this->field('do', 'admin');
        $this->field('page', 'elogtranslate');
        $this->field('tab', 'activity');
        if ($entry !== '') $this->field('entry', $entry);
        echo '<label>Month UTC <input type="month" name="usage_month" value="' . hsc($filters['month'] ?? '') . '"></label> ';
        echo '<label>Service <select name="usage_profile"><option value="">All</option>';
        $options = $plugin->store()->historyOptions();
        $profiles = array_unique(array_merge(array_keys($plugin->budgetProfiles()), $options['profile']));
        if (isset($filters['profile']) && !in_array($filters['profile'], $profiles, true)) $profiles[] = $filters['profile'];
        foreach ($profiles as $key) {
            echo '<option value="' . hsc($key) . '"' . (($filters['profile'] ?? '') === $key ? ' selected' : '') . '>' . hsc($key) . '</option>';
        }
        echo '</select></label> <label>Model <select name="usage_model"><option value="">All</option>';
        $models = $options['model'];
        if (isset($filters['model']) && !in_array($filters['model'], $models, true)) $models[] = $filters['model'];
        foreach ($models as $model) {
            echo '<option value="' . hsc($model) . '"' . (($filters['model'] ?? '') === $model ? ' selected' : '') . '>' . hsc($model) . '</option>';
        }
        echo '</select></label> <label>Logbook <select name="usage_book"><option value="">All</option>';
        $books = $options['book'];
        if (isset($filters['book']) && !in_array($filters['book'], $books, true)) $books[] = $filters['book'];
        foreach ($books as $book) {
            echo '<option value="' . hsc($book) . '"' . (($filters['book'] ?? '') === $book ? ' selected' : '') . '>' . hsc($book) . '</option>';
        }
        echo '</select></label> <label class="inline-check"><input type="checkbox" name="failures_only" value="1"'
            . (!empty($filters['failures_only']) ? ' checked' : '') . '> Failures only</label> ';
        echo '<button type="submit" class="elog-tr-btn">Filter</button> ';
        echo '<button type="submit" name="translation_csv" value="1" class="elog-tr-btn">Download CSV</button></form>';
        $rows = [];
        foreach ($history as $row) {
            $rows[] = [$row['id'], $row['started_at'] . ' UTC', $row['entry'], $row['language'], $row['actor'],
                $row['provider'], $row['profile'], $row['model'], $row['state'], $row['error_message'] ?? '—',
                $row['elapsed_ms'], $row['input_tokens'], $row['output_tokens'], $row['billed_characters'],
                $this->money($row['estimated_micros']), $row['views']];
        }
        $this->table(['#', 'Started', 'Log entry', 'Language', 'Actor', 'Provider', 'Service', 'Model',
            'Result', 'Error / Note', 'Duration (ms)', 'Input tokens', 'Output tokens', 'Billed characters',
            'Estimated USD', 'Stored views'], $rows, 2);
        echo '<p>Showing up to 100 matching attempts. Use CSV to download all rows.</p>';
    }

    private function renderTranslationStatus($plugin, $input, array $languages): void
    {
        $book = $input->get->str('status_book');
        $books = elog_get_logbooks();
        echo '<h2>Missing or outdated translations</h2><form class="elog-tr-inline-form" method="get" action="' . hsc(wl($GLOBALS['ID'], '', false, '&')) . '">';
        $this->field('id', $GLOBALS['ID']);
        $this->field('do', 'admin');
        $this->field('page', 'elogtranslate');
        $this->field('tab', 'status');
        echo '<label>Logbook <select name="status_book"><option value="">Choose a logbook</option>';
        foreach ($books as $available) echo '<option value="' . hsc($available) . '"' . ($book === $available ? ' selected' : '') . '>' . hsc($available) . '</option>';
        echo '</select></label> <button type="submit">Show status</button></form>';
        if (!in_array($book, $books, true)) return;
        $entries = elog_entry_ids($book);
        $page = max(1, min(10000, $input->get->int('status_page', 1)));
        $pageEntries = array_slice($entries, ($page - 1) * self::STATUS_PAGE_SIZE, self::STATUS_PAGE_SIZE);
        $rows = [];
        foreach ($pageEntries as $id) {
            try {
                $source = $plugin->manageSource($id);
                foreach ($languages as $code => $label) {
                    $published = $plugin->store()->defaults($id, $code, $source->hash);
                    $status = !$published ? 'Missing' :
                        ($published['source_hash'] !== $source->hash || $published['layout_hash'] !== $source->layout() ? 'Outdated' : 'Ready');
                    if ($status !== 'Ready') $rows[] = [$id, $source->title, $label, $status];
                }
            } catch (Throwable $error) {
                continue;
            }
        }
        echo '<p>Entries ' . hsc((string)count($pageEntries)) . ' of ' . hsc((string)count($entries)) . ' · Page ' . $page . '</p>';
        $this->table(['Log entry', 'Title', 'Language', 'Status'], $rows, 0);
        $base = ['do' => 'admin', 'page' => 'elogtranslate', 'tab' => 'status', 'status_book' => $book];
        if ($page > 1) echo '<a href="' . hsc(wl($GLOBALS['ID'], $base + ['status_page' => $page - 1], false, '&')) . '">Previous</a> ';
        if (count($entries) > $page * self::STATUS_PAGE_SIZE) {
            echo '<a href="' . hsc(wl($GLOBALS['ID'], $base + ['status_page' => $page + 1], false, '&')) . '">Next</a>';
        }
    }

    private function sendCsv(iterable $history): void
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="elog-translation-usage.csv"');
        header('Cache-Control: no-store');
        $stream = fopen('php://output', 'wb');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['ID', 'Started UTC', 'Entry', 'Language', 'Actor', 'Provider', 'Service',
            'Model', 'Result', 'Error', 'Duration ms', 'Input tokens', 'Output tokens', 'Billed characters',
            'Estimated USD', 'Held USD', 'Stored views', 'Input rate USD per million tokens',
            'Output rate USD per million tokens', 'Character rate USD per million characters'], ',', '"', '');
        foreach ($history as $row) {
            $cells = [$row['id'], $row['started_at'], $row['entry'], $row['language'], $row['actor'], $row['provider'],
                $row['profile'], $row['model'], $row['state'], $row['error_message'] ?? '', $row['elapsed_ms'], $row['input_tokens'], $row['output_tokens'],
                $row['billed_characters'], $this->csvMoney($row['estimated_micros']), $this->csvMoney($row['held_micros']),
                $row['views'], $this->csvMoney($row['input_rate_micros']), $this->csvMoney($row['output_rate_micros']),
                $this->csvMoney($row['character_rate_micros'])];
            fputcsv($stream, array_map([$this, 'spreadsheetCell'], $cells), ',', '"', '');
        }
        fclose($stream);
        exit;
    }

    private function spreadsheetCell(mixed $value): string
    {
        $value = (string)($value ?? '');
        return preg_match('/\A[\s\x00-\x1f]*[=+@-]/', $value) ? "'" . $value : $value;
    }

    private function money(mixed $micros): string
    {
        return is_numeric($micros) ? number_format((int)$micros / 1000000, 6, '.', '') : '—';
    }

    private function csvMoney(mixed $micros): string
    {
        return is_numeric($micros) ? number_format((int)$micros / 1000000, 6, '.', '') : '';
    }

    private function table(array $columns, array $rows, ?int $entryColumn = null): void
    {
        if (!$rows) {
            echo '<p>No records match the selected filters.</p>';
            return;
        }
        echo '<div class="elog-tr-table-wrap"><table class="table"><thead><tr>';
        foreach ($columns as $caption) echo '<th scope="col">' . hsc($caption) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($row as $column => $value) {
                $cell = hsc((string)($value ?? '—'));
                if ($column === $entryColumn) $cell = '<a href="' . hsc(wl($value, '', false, '&')) . '">' . $cell . '</a>';
                echo '<td>' . $cell . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
}
