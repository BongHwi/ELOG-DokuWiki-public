<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;

require_once __DIR__ . '/permissions.php';

/**
 * ELOG guard
 *
 * DokuWiki ACL levels are cumulative (upload > create > edit), so a user who may
 * create entries and upload files may also edit every existing entry. A logbook
 * needs "create and upload, but never edit". This plugin enforces that rule for
 * everyone who is not an administrator:
 *
 *  - saving: creating a page is allowed for a logged-in user with AUTH_CREATE;
 *    editing, deleting or reverting an existing page is refused. This covers the
 *    web editor, the ELOG template forms and the remote API, because all of them
 *    save through saveWikiText(). A separate form permits logbook managers to
 *    create and update a readable logbook's start page.
 *  - the editor actions (edit, save, preview, drafts, revert) are turned into "show".
 *  - section edit buttons are not rendered.
 *
 * Command line tools (bin/*.php) are not restricted.
 */
class action_plugin_elogguard extends ActionPlugin
{
    /** Open locks keyed by event so nested uploads release the right lock. */
    private $mediaLocks = [];

    /** Editor actions that only administrators may use. */
    protected const EDITOR_ACTIONS = ['edit', 'save', 'preview', 'draft', 'draftdel', 'recover', 'revert'];

    /** @inheritDoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('COMMON_WIKIPAGE_SAVE', 'BEFORE', $this, 'guardSave', null, -1000);
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'guardAction', null, -1000);
        $controller->register_hook('MEDIAMANAGER_STARTED', 'BEFORE', $this, 'guardMediaManager', null, -1000);
        $controller->register_hook('MEDIA_UPLOAD_FINISH', 'BEFORE', $this, 'guardMediaUpload', null, -1000);
        $controller->register_hook('MEDIA_UPLOAD_FINISH', 'AFTER', $this, 'releaseMediaLock', null, 1000);
        $controller->register_hook('MEDIA_DELETE_FILE', 'BEFORE', $this, 'guardMediaDelete', null, -1000);
        $controller->register_hook('HTML_SECEDIT_BUTTON', 'BEFORE', $this, 'hideSectionEdit');
    }

    /**
     * Permit the book-information form and new pages from authenticated writers.
     */
    public function guardSave(Event $event)
    {
        global $INPUT;

        if (PHP_SAPI === 'cli') return;
        if (auth_isadmin()) return;

        $id = (string)($event->data['id'] ?? '');
        if (($GLOBALS['elog_book_start_save'] ?? null) === $id && elog_can_manage_book_start($id)) return;
        $isCreate = (($event->data['changeType'] ?? null) === DOKU_CHANGE_TYPE_CREATE);
        $loggedIn = !blank($INPUT->server->str('REMOTE_USER'));

        // A logbook's optional start page is managed through its dedicated form.
        if ($isCreate && elog_is_book_start_id($id)) {
            $event->preventDefault();
            $event->stopPropagation();
            msg('Only a logbook manager can create book information.', -1);
            return;
        }

        if ($isCreate && $loggedIn && $id !== '' && auth_quickaclcheck($id) >= AUTH_CREATE) return;

        $event->preventDefault();
        $event->stopPropagation();
        msg(
            $isCreate
                ? 'You need to log in with posting rights to create an entry.'
                : 'Existing entries can only be changed by an administrator. Use Reply to add a correction.',
            -1
        );
    }

    /**
     * Keep non-administrators out of the page editor.
     */
    public function guardAction(Event $event)
    {
        global $conf;
        $act = $event->data;
        if (is_array($act)) $act = key($act);
        $act = strtolower((string)$act);

        // ELOG's template handles these actions after DokuWiki's action router.
        if (($conf['template'] ?? '') === 'elog' && in_array($act, [
            'newlog', 'reply', 'elog_preview', 'newlog_save', 'edit_save', 'attach', 'attach_save',
            'photos', 'rootplots', 'upload_root_temp', 'add_logbook', 'delete_page',
            'elog_book_info_edit', 'elog_book_info_save'
        ], true)) {
            $event->data = 'show';
            return;
        }

        if (!in_array($act, self::EDITOR_ACTIONS, true)) return;
        if (auth_isadmin()) return;

        $event->data = 'show';
    }

    /** Protect numbered attachments and in-progress ROOT uploads in logbook namespaces. */
    protected function isLogbookMedia($id)
    {
        global $conf;
        $id = cleanID((string)$id);
        $ns = getNS($id);
        $top = explode(':', (string)$ns, 2)[0];
        return $top !== '' && !in_array($top, ['wiki', 'playground', 'help', 'archive'], true)
            && is_dir($conf['datadir'] . '/' . utf8_encodeFN($top))
            && preg_match('/^(?:[0-9]+_.+|temp_[a-f0-9]{10}_[0-9]+_.+\.root)$/i', noNS($id));
    }

    /** Core restore and JPEG metadata saves bypass MEDIA_UPLOAD_FINISH. */
    public function guardMediaManager(Event $event)
    {
        global $INPUT, $IMG;
        if (auth_isadmin()) return;
        $mediaAction = $INPUT->str('mediado');
        $savesMeta = array_key_exists('save', $INPUT->arr('do')) || $mediaAction === 'save'
            || array_key_exists('save', $INPUT->arr('mediado'));
        if (($savesMeta && $this->isLogbookMedia($IMG ?? ''))
            || ($mediaAction === 'restore' && $this->isLogbookMedia($INPUT->str('image')))) {
            http_response_code(403);
            exit('Numbered logbook attachments cannot be changed by members.');
        }
    }

    public function guardMediaUpload(Event $event)
    {
        global $conf;
        $id = cleanID((string)($event->data[2] ?? ''));
        if (!$this->isLogbookMedia($id)) return;

        // Core checks existence before this event. Serialize and check again so
        // simultaneous first uploads cannot overwrite each other.
        // A fixed pool keeps the number of lock files bounded on long-running logbooks.
        $lock = @fopen($conf['lockdir'] . '/elog-media-' . substr(hash('sha256', $id), 0, 2) . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            $event->preventDefault();
            $event->result = ['Could not lock logbook attachment.', -1];
            return;
        }
        $this->mediaLocks[spl_object_id($event)] = $lock;
        clearstatcache(true, mediaFN($id));
        $exists = file_exists(mediaFN($id));
        if ($exists && empty($event->data[4])) {
            $event->preventDefault();
            $event->result = ['An attachment already exists at this ID.', -1];
        } elseif (!auth_isadmin() && ($exists || file_exists(mediaMetaFN($id, '.changes')))) {
            $event->preventDefault();
            $event->result = ['Numbered logbook attachments cannot be changed by members.', -1];
        }
    }

    public function releaseMediaLock(Event $event)
    {
        $key = spl_object_id($event);
        if (!isset($this->mediaLocks[$key])) return;
        $lock = $this->mediaLocks[$key];
        unset($this->mediaLocks[$key]);
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    public function guardMediaDelete(Event $event)
    {
        if (auth_isadmin() || !$this->isLogbookMedia($event->data['id'] ?? '')) return;
        $event->preventDefault();
        $event->stopPropagation();
        msg('Numbered logbook attachments cannot be deleted by members.', -1);
    }

    /**
     * Do not render section edit buttons for non-administrators.
     */
    public function hideSectionEdit(Event $event)
    {
        if (empty($GLOBALS['elog_rendering_book_info']) && auth_isadmin()) return;

        $event->preventDefault();
        $event->result = '';
    }
}
