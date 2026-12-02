<?php
/** Native directory and help index for the workspace template. */

function elog_workspace_facets() {
    return ['group' => 'Group', 'experiment' => 'Experiment', 'site' => 'Site', 'year' => 'Year'];
}

/** Keep directory tags in DokuWiki's protected data tree, independent of page metadata. */
function elog_workspace_tag_path($book) {
    global $conf;
    return rtrim($conf['savedir'], '/\\') . '/elog-workspace/' . sha1($book) . '.json';
}

function elog_workspace_read_tags($book) {
    $path = elog_workspace_tag_path($book);
    $raw = @file_get_contents($path);
    $tags = $raw === false ? [] : json_decode($raw, true);
    $result = [];
    foreach (elog_workspace_facets() as $key => $label) {
        $result[$key] = [];
        if (!isset($tags[$key]) || !is_array($tags[$key])) continue;
        foreach ($tags[$key] as $value) {
            if (is_string($value) && trim($value) !== '') $result[$key][] = trim($value);
        }
    }
    return $result;
}

function elog_workspace_tag_version($tags) {
    return hash('sha256', json_encode($tags));
}

/** Called before output; reject stale edits rather than silently overwriting them. */
function elog_workspace_handle_tags() {
    global $conf, $INFO;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['do'] ?? '') !== 'elog_tags') return;
    if (empty($INFO['isadmin']) || !checkSecurityToken()) {
        msg('You are not allowed to edit logbook tags.', -1);
        return;
    }
    $book = isset($_POST['book']) && is_string($_POST['book']) ? $_POST['book'] : '';
    if (!in_array($book, elog_get_logbooks(), true)) {
        msg('Logbook not found or not readable.', -1);
        return;
    }
    $tags = [];
    foreach (elog_workspace_facets() as $key => $label) {
        $input = $_POST['tags'][$key] ?? '';
        if (!is_string($input) || strlen($input) > 2000) {
            msg('Invalid tags.', -1);
            return;
        }
        $values = [];
        foreach (explode(',', $input) as $value) {
            $value = trim($value);
            if ($value === '') continue;
            if (strlen($value) > 120 || preg_match('/[\x00-\x1f\x7f]/', $value) || ($key === 'year' && !preg_match('/^\d{4}$/D', $value))) {
                msg('Invalid ' . $label . ' tag. Years must use four digits.', -1);
                return;
            }
            if (!in_array($value, $values, true)) $values[] = $value;
        }
        $tags[$key] = $values;
    }
    $path = elog_workspace_tag_path($book);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        msg('Could not create the tag storage directory.', -1);
        return;
    }
    $lock = @fopen($path . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        if ($lock) fclose($lock);
        msg('Could not lock logbook tags.', -1);
        return;
    }
    $version = $_POST['tag_version'] ?? '';
    if (!is_string($version) || !hash_equals(elog_workspace_tag_version(elog_workspace_read_tags($book)), $version)) {
        flock($lock, LOCK_UN);
        fclose($lock);
        msg('Tags changed while you were editing. Reload the page and try again.', -1);
        return;
    }
    $temp = tempnam($dir, '.tags-');
    $json = json_encode($tags, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $saved = $temp !== false && $json !== false && file_put_contents($temp, $json . "\n") !== false && @rename($temp, $path);
    if ($temp !== false && is_file($temp)) @unlink($temp);
    flock($lock, LOCK_UN);
    fclose($lock);
    if (!$saved) {
        msg('Could not save logbook tags.', -1);
        return;
    }
    msg('Logbook tags saved.', 1);
    send_redirect(wl($conf['start'], '', true, '&'));
}

/** Split only at a top-level section heading, never inside a plugin wrapper. */
function elog_workspace_split_home($html) {
    $pattern = '~<!--.*?-->|<(script|style)\b[^>]*>.*?</\1\s*>|</?[a-z][a-z0-9:-]*(?:"[^"]*"|\'[^\']*\'|[^\'">])*>~is';
    preg_match_all($pattern, $html, $tokens, PREG_OFFSET_CAPTURE);
    $stack = [];
    $sawTitle = false;
    $void = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
    foreach ($tokens[0] as $token) {
        $tag = $token[0];
        if (!preg_match('~^<(/?)([a-z][a-z0-9:-]*)\b~i', $tag, $match)) continue;
        $name = strtolower($match[2]);
        if (!$match[1] && !$stack && $name === 'h1') $sawTitle = true;
        if (!$match[1] && !$stack && $sawTitle && preg_match('/^h[2-6]$/', $name)) {
            return [substr($html, 0, $token[1]), substr($html, $token[1])];
        }
        if ($match[1]) {
            if ($stack && end($stack) === $name) array_pop($stack);
        } elseif (!in_array($name, $void, true) && !preg_match('~/\s*>$~', $tag) && $name !== 'script' && $name !== 'style') {
            $stack[] = $name;
        }
    }
    return [$html, ''];
}

function elog_workspace_render_home($delete_view_digest = '') {
    global $conf, $INFO, $ID;
    // Keep DokuWiki's rendering and plugin output; place the directory before
    // the first section after the page title and introduction.
    ob_start();
    tpl_content(false);
    $content = ob_get_clean();
    $parts = elog_workspace_split_home($content);
    echo '<section class="workspace-intro">' . $parts[0] . '</section>';
    $books = [];
    $options = array_fill_keys(array_keys(elog_workspace_facets()), []);
    foreach (elog_get_logbooks() as $book) {
        $tags = elog_workspace_read_tags($book);
        $dates = [];
        $ids = elog_entry_ids($book);
        foreach ($ids as $id) {
            $meta = p_get_metadata($id);
            $date = (int)($meta['date']['created'] ?? @filemtime(wikiFN($id)));
            if ($date > 0) $dates[] = $date;
        }
        $display = $tags;
        foreach ($dates as $date) $display['year'][] = date('Y', $date);
        foreach ($display as $key => $values) {
            $display[$key] = array_values(array_unique($values));
            foreach ($display[$key] as $value) $options[$key][$value] = $value;
        }
        $books[] = ['id' => $book, 'tags' => $tags, 'display' => $display, 'count' => count($ids),
            'first' => $dates ? min($dates) : null, 'last' => $dates ? max($dates) : null];
    }
    $selected = [];
    foreach (elog_workspace_facets() as $key => $label) {
        $value = $_GET['directory_' . $key] ?? '';
        $selected[$key] = is_string($value) ? $value : '';
        natcasesort($options[$key]);
    }
    $matching = array_values(array_filter($books, function ($book) use ($selected) {
        foreach ($selected as $key => $value) if ($value !== '' && !in_array($value, $book['display'][$key], true)) return false;
        return true;
    }));
    $count = count($matching) . (count($matching) !== count($books) ? ' of ' . count($books) : '');
    echo '<section class="workspace-directory" aria-labelledby="directory-title"><div class="directory-heading"><h2 id="directory-title">Logbooks <span role="status">' . hsc($count) . '</span></h2>';
    echo '<details class="directory-filters"><summary>Filters</summary><form method="get" action="' . hsc(DOKU_URL . 'doku.php') . '"><input type="hidden" name="id" value="' . hsc($conf['start']) . '"><div class="directory-filter-grid">';
    foreach (elog_workspace_facets() as $key => $label) {
        echo '<label>' . hsc($label) . '<select name="directory_' . hsc($key) . '"><option value="">All</option>';
        foreach ($options[$key] as $value) echo '<option value="' . hsc($value) . '"' . ($selected[$key] === $value ? ' selected' : '') . '>' . hsc($value) . '</option>';
        echo '</select></label>';
    }
    echo '</div><button type="submit">Apply filters</button> <a href="' . hsc(wl($conf['start'])) . '">Clear</a></form></details>';
    ?>
    <?php if (!empty($INFO['isadmin'])): ?>
    <details class="workspace-menu workspace-home-menu"><summary aria-label="Home administration">⋯</summary><div class="workspace-menu-panel">
    <form method="post" action="<?php echo wl($ID) ?>" class="workspace-new-book">
        <input type="hidden" name="do" value="add_logbook">
        <input type="hidden" name="sectok" value="<?php echo getSecurityToken() ?>">
        <input type="text" name="new_logbook_name" aria-label="New logbook name" placeholder="Logbook name" required>
        <button type="submit">New Logbook</button>
    </form>
    <?php elog_render_page_edit_actions($ID, $delete_view_digest, ' home'); ?>
    </div></details>
    <?php endif; ?>
    <?php
    echo '</div>';
    $query = [];
    foreach ($selected as $key => $value) if ($value !== '') $query['directory_' . $key] = $value;
    if ($query) {
        echo '<div class="directory-active-filters" aria-label="Active filters">';
        foreach (elog_workspace_facets() as $key => $label) {
            if ($selected[$key] === '') continue;
            $remaining = $query;
            unset($remaining['directory_' . $key]);
            echo '<a href="' . hsc(wl($conf['start'], $remaining, false, '&')) . '" aria-label="Remove ' . hsc($label . ': ' . $selected[$key]) . '">' . hsc($label . ': ' . $selected[$key]) . ' ×</a>';
        }
        echo '<a class="directory-clear" href="' . hsc(wl($conf['start'])) . '">Clear all</a></div>';
    }
    if ($matching) echo '<table class="directory-list" aria-label="Logbooks"><thead><tr><th scope="col">Logbook</th><th scope="col">First entry (' . hsc(date('T')) . ')</th><th scope="col">Last entry (' . hsc(date('T')) . ')</th><th scope="col" class="directory-count">Entries</th>' . (!empty($INFO['isadmin']) ? '<th scope="col"><span class="directory-visually-hidden">Actions</span></th>' : '') . '</tr></thead><tbody>';
    foreach ($matching as $book) {
        echo '<tr class="directory-row"><th scope="row" class="directory-book"><a class="directory-book-name" href="' . hsc(wl($book['id'] . ':' . $conf['start'])) . '">' . hsc(strtoupper($book['id'])) . '</a><div class="directory-tags">';
        foreach (elog_workspace_facets() as $key => $label) foreach ($book['display'][$key] as $value) {
            $tagQuery = $query;
            $tagQuery['directory_' . $key] = $value;
            echo '<a href="' . hsc(wl($conf['start'], $tagQuery, false, '&')) . '"><b>' . hsc($label) . '</b> ' . hsc($value) . '</a>';
        }
        echo '</div></th><td class="directory-first">' . ($book['first'] ? '<time datetime="' . hsc(date('c', $book['first'])) . '">' . hsc(date('j M Y', $book['first'])) . '</time>' : '—') . '</td>';
        echo '<td class="directory-last"><span class="directory-mobile-label">Last entry · </span>' . ($book['last'] ? '<time datetime="' . hsc(date('c', $book['last'])) . '">' . hsc(date('j M Y H:i', $book['last'])) . '</time>' : '—') . '</td>';
        echo '<td class="directory-count">' . (int)$book['count'] . '<span class="directory-mobile-label">' . ($book['count'] === 1 ? ' entry' : ' entries') . '</span></td>';
        if (!empty($INFO['isadmin'])) {
            echo '<td class="directory-actions"><details class="directory-editor"><summary aria-label="Edit tags for ' . hsc($book['id']) . '">⋯</summary><form method="post" action="' . hsc(wl($conf['start'])) . '"><h4>Edit tags: ' . hsc($book['id']) . '</h4><p>Separate values with commas. Years must use four digits.</p><input type="hidden" name="do" value="elog_tags"><input type="hidden" name="sectok" value="' . hsc(getSecurityToken()) . '"><input type="hidden" name="book" value="' . hsc($book['id']) . '"><input type="hidden" name="tag_version" value="' . hsc(elog_workspace_tag_version($book['tags'])) . '">';
            foreach (elog_workspace_facets() as $key => $label) echo '<label>' . hsc($label) . '<input name="tags[' . hsc($key) . ']" value="' . hsc(implode(', ', $book['tags'][$key])) . '"></label>';
            echo '<button type="submit">Save tags</button></form></details></td>';
        }
        echo '</tr>';
    }
    if ($matching) echo '</tbody></table>';
    else echo '<p class="directory-empty">No matching logbooks.</p>';
    echo '</section>';
    if (!empty($parts[1])) echo '<details class="workspace-site-content"><summary>Using this logbook</summary>' . $parts[1] . '</details>';
}

function elog_workspace_render_help_index() {
    // Render the actual page first so section links use DokuWiki's own generated IDs.
    ob_start();
    tpl_content(false);
    $content = ob_get_clean();
    preg_match_all('/<h[2-5]\b[^>]*\bid="([^"]+)"[^>]*>(.*?)<\/h[2-5]>/is', $content, $headings, PREG_SET_ORDER);
    echo '<nav class="workspace-help-index" aria-label="Help topics"><h2>Help topics</h2><ul>';
    foreach ($headings as $heading) {
        $title = trim(html_entity_decode(strip_tags($heading[2]), ENT_QUOTES, 'UTF-8'));
        if ($title !== '') echo '<li><a href="#' . hsc(html_entity_decode($heading[1], ENT_QUOTES, 'UTF-8')) . '">' . hsc($title) . '<span aria-hidden="true">→</span></a></li>';
    }
    echo '<li><a href="#workspace-administration">Administration <span aria-hidden="true">→</span></a></li></ul></nav>';
    echo '<div class="workspace-help-content">' . $content . '</div>';
    echo '<section class="workspace-help-admin" id="workspace-administration"><h2>Administration</h2><p>Administrators can create logbooks from Home and edit their directory tags using the menu beside each logbook. Configure accounts and access permissions through Configure. Use the existing archive and page management controls to manage older logbooks.</p></section>';
}
