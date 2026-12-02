<?php
/**
 * Helper functions for the elog template
 */

/**
 * Determine an author string from DokuWiki metadata.
 *
 * In some remote/XML-RPC setups, the `creator` field can be missing/empty even
 * though the page has an Author header. Use the last change only as a fallback.
 */
function elog_meta_author($meta, $embedded = '') {
    $creator = trim((string)($meta['creator'] ?? ''));
    if ($creator !== '') return $creator;
    if ($embedded !== '') return $embedded;
    $user = '';
    if (is_array($meta)) {
        $user = trim((string)($meta['last_change']['user'] ?? ''));
        if ($user === '' && !empty($meta['contributor']) && is_array($meta['contributor'])) {
            $user = (string) reset($meta['contributor']);
        }
        if ($user === '') $user = trim((string)($meta['user'] ?? ''));
    }
    if ($user === '') return 'Anonymous';

    return $user;
}

/**
 * Check if the current page is a logbook listing page
 * (i.e. the start page of a namespace, but not the root start page)
 */
function elog_is_logbook_root() {
    global $ID, $conf;
    
    // If we are at root, we are not in a logbook
    if ($ID == $conf['start']) return false;

    // Check if the current page name matches the start page name
    $idParts = explode(':', $ID);
    $pageName = array_pop($idParts);
    
    if ($pageName == $conf['start'] && count($idParts) > 0) {
        // Only treat namespaces under a known logbook as logbook roots.
        // This prevents system namespaces like help/ and archive/ from getting
        // logbook rendering/actions (New Log / Find / Photos, entry list, etc).
        $top = $idParts[0];
        $logbooks = elog_get_logbooks();
        return in_array($top, $logbooks, true);
    }
    
    // Also handle the case where the ID is exactly the namespace name (if default behavior is different)
    // But usually DokuWiki handles that by redirecting to :start
    
    return false;
}

/**
 * Get pages in the current namespace
 */
/** Return the readable numeric entry IDs in a single logbook. */
function elog_entry_ids($ns) {
    global $conf;
    if ($ns === '' || $ns === false) return [];
    $dir = dirname(wikiFN($ns . ':' . $conf['start']));
    if (!is_dir($dir)) return [];

    $ids = [];
    foreach (scandir($dir) as $file) {
        if (!preg_match('/^([0-9]+)\.txt$/D', $file, $match)) continue;
        $id = $ns . ':' . $match[1];
        if (auth_quickaclcheck($id) >= AUTH_READ) $ids[] = $id;
    }
    return $ids;
}

function elog_get_pages($ns) {
    $pages = [];
    foreach (elog_entry_ids($ns) as $id) {
        $data = elog_get_entry_data($id);
        $meta = p_get_metadata($id);
        $pages[] = [
            'id' => noNS($id),
            'full_id' => $id,
            'date' => $meta['date']['created'] ?? filemtime(wikiFN($id)),
            'author' => elog_meta_author($meta, $data['author']),
            'subject' => $data['subject'] ?: ($meta['title'] ?? noNS($id)),
            'type' => $data['type'],
            'category' => $data['category'],
            'tags' => $data['tags'],
            'reply_to' => $data['reply_to'],
        ];
    }
    usort($pages, function ($a, $b) {
        return ($b['date'] <=> $a['date']) ?: strnatcmp($b['id'], $a['id']);
    });
    return $pages;
}

/**
 * Get existing metadata (Categories and Tags) from the current namespace
 */
function elog_get_existing_metadata($ns) {
    $pages = elog_get_pages($ns);
    $categories = array();
    $tags = array();
    
    foreach ($pages as $p) {
        if (!empty($p['category'])) {
            $categories[] = $p['category'];
        }
        if (!empty($p['tags'])) {
            // Tags can be comma separated
            $page_tags = explode(',', $p['tags']);
            foreach ($page_tags as $t) {
                $t = trim($t);
                if (!empty($t)) $tags[] = $t;
            }
        }
    }
    
    return array(
        'categories' => array_unique($categories),
        'tags' => array_unique($tags),
        // Initialize types if needed, though they are usually fixed
    );
}

/**
 * Render Metadata Table for View Page
 */
function elog_render_view_metadata() {
    global $ID, $conf;
    
    $data = elog_get_entry_data($ID);
    $type = $data['type'];
    $category = $data['category'];
    $tag_list = array_filter(array_map('trim', explode(',', $data['tags'])), 'strlen');
    $subject = $data['subject'] ?: (p_get_metadata($ID, 'title') ?: noNS($ID));

    // Base ID for filters (current namespace start page)
    $filter_base_id = getNS($ID) . ':' . $conf['start'];
    
    echo '<div class="card mb-3 shadow-sm">';
    echo '<div class="card-body p-2">';
    echo '<table class="table table-borderless table-sm mb-0">';
    echo '<tr>';
    
    // Subject
    echo '<td style="width: auto;"><strong>Subject:</strong> ';
    echo '<span class="fw-bold">' . hsc($subject) . '</span>';
    echo '</td>';
    
    // Type
    echo '<td style="width: auto;"><strong>Type:</strong> ';
    $url = wl($filter_base_id, ['filter_type' => $type]);
    echo '<a href="' . $url . '" class="badge bg-secondary text-decoration-none">' . hsc($type) . '</a>';
    echo '</td>';
    
    // Category
    echo '<td style="width: auto;"><strong>Category:</strong> ';
    $url = wl($filter_base_id, ['filter_category' => $category]);
    echo '<a href="' . $url . '" class="badge bg-info text-dark text-decoration-none">' . hsc($category) . '</a>';
    echo '</td>';
    
    // Tags
    echo '<td style="width: auto;"><strong>Tags:</strong> ';
    if (empty($tag_list)) {
        echo '<span class="text-muted small">None</span>';
    } else {
        foreach ($tag_list as $t) {
            $url = wl($filter_base_id, ['filter_tag' => $t]);
            echo '<a href="' . $url . '" class="badge elog-tag me-1 text-decoration-none" data-tag="' . hsc(strtolower($t)) . '">' . hsc($t) . '</a>';
        }
    }
    echo '</td>';
    
    echo '</tr>';
    echo '</table>';
    echo '</div></div>';
}

/**
 * Render the ELOG control bar (Search/Filter/Pagination)
 */
function elog_render_controls($categories, $years, $current_filters) {
    global $ID;
    
    $months = array('01','02','03','04','05','06','07','08','09','10','11','12');
    $limits = array(20, 50, 100, 200);
    
    echo '<div class="card mb-3 bg-light">';
    echo '<div class="card-body p-2">';
    echo '<form action="' . wl($ID) . '" method="get" class="row g-2 align-items-center mb-0">';
    echo '<input type="hidden" name="id" value="' . $ID . '" />';
    echo '<input type="hidden" name="mode" value="' . ($current_filters['mode'] ?? 'summary') . '" />';
    if (!empty($current_filters['filter_tag'])) {
        echo '<input type="hidden" name="filter_tag" value="' . hsc($current_filters['filter_tag']) . '" />';
    }
    if (!empty($current_filters['filter_type'])) {
        echo '<input type="hidden" name="filter_type" value="' . hsc($current_filters['filter_type']) . '" />';
    }
    
    // Find ID
    echo '<div class="col-auto">';
    echo '<label class="visually-hidden">Find ID</label>';
    echo '<div class="input-group input-group-sm">';
    echo '<span class="input-group-text">ID</span>';
    echo '<input type="text" name="find_id" class="form-control" placeholder="Jump to..." value="' . hsc($current_filters['find_id']) . '" size="5">';
    echo '</div></div>';
    
    // Category Filter
    echo '<div class="col-auto">';
    echo '<select name="filter_category" class="form-select form-select-sm">';
    echo '<option value="">All Categories</option>';
    foreach ($categories as $cat) {
        $selected = ($current_filters['filter_category'] == $cat) ? 'selected="selected"' : '';
        echo '<option value="' . hsc($cat) . '" ' . $selected . '>' . hsc($cat) . '</option>';
    }
    echo '</select></div>';
    
    // Date Filter
    echo '<div class="col-auto">';
    echo '<div class="input-group input-group-sm">';
    echo '<select name="filter_year" class="form-select"><option value="">Year</option>';
    foreach ($years as $y) {
        $selected = ($current_filters['filter_year'] == $y) ? 'selected="selected"' : '';
        echo '<option value="' . $y . '" ' . $selected . '>' . $y . '</option>';
    }
    echo '</select>';
    echo '<select name="filter_month" class="form-select"><option value="">Mon</option>';
    foreach ($months as $m) {
        $selected = ($current_filters['filter_month'] == $m) ? 'selected="selected"' : '';
        echo '<option value="' . $m . '" ' . $selected . '>' . $m . '</option>';
    }
    echo '</select></div></div>';
    
    // Entries per page
    echo '<div class="col-auto ms-auto">';
    echo '<div class="input-group input-group-sm">';
    echo '<span class="input-group-text">Show</span>';
    echo '<select name="limit" class="form-select">';
    foreach ($limits as $l) {
        $selected = ($current_filters['limit'] == $l) ? 'selected="selected"' : '';
        echo '<option value="' . $l . '" ' . $selected . '>' . $l . '</option>';
    }
    echo '<option value="all" ' . ($current_filters['limit'] == 'all' ? 'selected="selected"' : '') . '>All</option>';
    echo '</select>';
    echo '</div></div>';
    
    echo '<div class="col-auto">';
    echo '<button type="submit" class="btn btn-sm btn-primary">Go</button>';
    echo '</div>';
    
    echo '</form>';
    
    // Show active filters (Type/Tag) if any
    if (!empty($current_filters['filter_tag']) || !empty($current_filters['filter_type'])) {
        echo '<div class="mt-2 small">';
        if (!empty($current_filters['filter_type'])) {
             echo '<span class="me-2">Type: <strong>' . hsc($current_filters['filter_type']) . '</strong> <a href="' . wl($ID, array_diff_key($_GET, ['filter_type' => ''])) . '" class="text-danger">&times;</a></span>';
        }
        if (!empty($current_filters['filter_tag'])) {
             echo '<span class="me-2">Tag: <strong>' . hsc($current_filters['filter_tag']) . '</strong> <a href="' . wl($ID, array_diff_key($_GET, ['filter_tag' => ''])) . '" class="text-danger">&times;</a></span>';
        }
        echo '</div>';
    }
    
    echo '</div></div>';
}

/**
 * Build a threaded (tree) list from flat pages array
 * Returns flat array with thread_depth and reply_count added
 */
function elog_build_threaded_list($pages) {
    // Index pages by their numeric ID
    $by_id = [];
    foreach ($pages as &$p) {
        $by_id[$p['id']] = &$p;
    }
    unset($p);

    // Build children map and count replies
    $children = [];
    foreach ($pages as &$p) {
        $p['reply_count'] = 0;
        $p['thread_depth'] = 0;
        if (!empty($p['reply_to']) && isset($by_id[$p['reply_to']])) {
            $children[$p['reply_to']][] = $p['id'];
        }
    }
    unset($p);

    // Count direct replies for each entry
    foreach ($children as $parent_id => $child_ids) {
        if (isset($by_id[$parent_id])) {
            $by_id[$parent_id]['reply_count'] = count($child_ids);
        }
    }

    // Find root entries (no reply_to, or reply_to parent not in filtered set)
    $roots = [];
    foreach ($pages as $p) {
        if (empty($p['reply_to']) || !isset($by_id[$p['reply_to']])) {
            $roots[] = $p['id'];
        }
    }

    // Sort roots by date descending (newest first)
    usort($roots, function($a, $b) use ($by_id) {
        return $by_id[$b]['date'] - $by_id[$a]['date'];
    });

    // DFS to build flat threaded list
    $result = [];
    $stack = [];
    // Push roots in reverse so first root is processed first
    for ($i = count($roots) - 1; $i >= 0; $i--) {
        $stack[] = ['id' => $roots[$i], 'depth' => 0];
    }

    $visited = [];
    while (!empty($stack)) {
        $item = array_pop($stack);
        $id = $item['id'];
        $depth = $item['depth'];

        if (isset($visited[$id]) || !isset($by_id[$id])) continue;
        $visited[$id] = true;

        $entry = $by_id[$id];
        $entry['thread_depth'] = min($depth, 10);
        $result[] = $entry;

        // Push children (sorted by date ascending, reversed for stack)
        if (isset($children[$id])) {
            $child_ids = $children[$id];
            usort($child_ids, function($a, $b) use ($by_id) {
                return $by_id[$b]['date'] - $by_id[$a]['date'];
            });
            foreach ($child_ids as $cid) {
                $stack[] = ['id' => $cid, 'depth' => $depth + 1];
            }
        }
    }

    // Old or imported records may form a reply cycle and have no root.
    foreach ($pages as $page) {
        if (!isset($visited[$page['id']])) $result[] = $page;
    }
    return $result;
}

/**
 * Render the ELOG list
 */
function elog_render_list() {
    global $ID;
    
    global $INPUT;
    $all_pages = elog_get_pages(getNS($ID));
    $mode = $INPUT->get->str('mode', 'summary');
    if (!in_array($mode, ['summary', 'threaded', 'full'], true)) $mode = 'summary';
    $find_id = $INPUT->get->str('find_id');
    $filter_category = $INPUT->get->str('filter_category');
    $filter_type = $INPUT->get->str('filter_type');
    $filter_tag = $INPUT->get->str('filter_tag');
    $filter_year = $INPUT->get->str('filter_year');
    $filter_month = $INPUT->get->str('filter_month');
    $limit = $INPUT->get->str('limit', '20');
    if (!in_array($limit, ['20', '50', '100', '200', 'all'], true)) $limit = '20';
    $page_size = $limit === 'all' ? max(1, count($all_pages)) : (int) $limit;
    $page_num = $INPUT->get->int('page', 1);
    $years = array_unique(array_map(function ($page) {
        return date('Y', $page['date']);
    }, $all_pages));
    rsort($years);

    // Extract Categories for dropdown
    $categories = array_unique(array_map(function($p) { return $p['category']; }, $all_pages));
    sort($categories);
    
    // Filter Logic
    $filtered_pages = array_filter($all_pages, function($p) use ($find_id, $filter_category, $filter_type, $filter_tag, $filter_year, $filter_month) {
        // ID Filter
        if ($find_id !== '' && stripos($p['id'], $find_id) === false) return false;
        
        // Category Filter
        if (!empty($filter_category) && $p['category'] != $filter_category) return false;
        
        // Type Filter
        if (!empty($filter_type) && $p['type'] != $filter_type) return false;
        
        // Tag Filter (contains)
        if (!empty($filter_tag)) {
            // Check if tag exists in comma-separated list
            $ptags = array_map('trim', explode(',', $p['tags']));
            if (!in_array($filter_tag, $ptags)) return false;
        }
        
        // Date Filter
        if (!empty($filter_year) && date('Y', $p['date']) != $filter_year) return false;
        if (!empty($filter_month) && date('m', $p['date']) != $filter_month) return false;
        
        return true;
    });
    
    // Build threaded list if in threaded mode (before pagination)
    if ($mode == 'threaded') {
        $filtered_pages = elog_build_threaded_list($filtered_pages);
    }

    // Pagination Logic
    $total_entries = count($filtered_pages);
    $total_pages = ceil($total_entries / $page_size);
    if ($page_num > $total_pages) $page_num = $total_pages;
    if ($page_num < 1) $page_num = 1;

    $offset = ($page_num - 1) * $page_size;
    $display_pages = array_slice($filtered_pages, $offset, $page_size);
    
    // Render
    elog_render_controls($categories, $years, compact('mode', 'find_id', 'filter_category', 'filter_type', 'filter_tag', 'filter_year', 'filter_month', 'limit'));
    
    // Mode Switcher
    echo '<div class="mb-2">';
    echo '<span class="fw-bold me-2">Mode:</span>';
    $modes = ['full' => 'Full', 'summary' => 'Summary', 'threaded' => 'Threaded'];
    $links = [];
    foreach ($modes as $m => $label) {
        if ($mode == $m) {
            $links[] = '<span class="text-dark fw-bold">' . $label . '</span>';
        } else {
            $links[] = '<a href="' . wl($ID, array_merge($_GET, ['mode' => $m])) . '">' . $label . '</a>';
        }
    }
    echo implode(' | ', $links);
    echo '</div>';

    if (empty($display_pages)) {
        echo '<div class="alert alert-info">No matching entries found.</div>';
        return;
    }

    echo '<div class="table-responsive">';
    echo '<table class="table table-striped table-bordered table-hover table-sm">';
    
    // Header
    echo '<thead class="table-light">';
    echo '<tr>';
    echo '<th style="width: 5%">ID</th>';
    echo '<th style="width: 15%">Date</th>';
    echo '<th style="width: 10%">Author</th>';
    echo '<th style="width: 10%">Type</th>';
    echo '<th style="width: 10%">Category</th>';
    echo '<th style="width: 50%">Subject</th>';
    echo '</tr>';
    echo '</thead><tbody>';
    
    foreach ($display_pages as $page) {
        $dateStr = date('D M d H:i:s Y', $page['date']);
        
        echo '<tr>';
        echo '<td class="text-center"><a href="' . wl($page['full_id']) . '">' . hsc($page['id']) . '</a></td>';
        echo '<td class="text-nowrap">' . $dateStr . '</td>';
        echo '<td>' . hsc($page['author']) . '</td>';
        echo '<td>' . hsc($page['type']) . '</td>';
        echo '<td>' . hsc($page['category']) . '</td>';
        echo '<td>';
        $thread_depth = $page['thread_depth'] ?? 0;
        if ($thread_depth > 0 && $mode == 'threaded') {
            echo '<span class="thread-indent" style="padding-left:' . ($thread_depth * 20) . 'px">';
            echo '<span class="text-muted">└</span> ';
        }
        echo '<a href="' . wl($page['full_id']) . '">' . hsc($page['subject']) . '</a>';
        $reply_count = $page['reply_count'] ?? 0;
        if ($reply_count > 0 && $mode == 'threaded') {
            echo ' <span class="badge bg-info text-dark reply-badge">' . $reply_count . ' repl' . ($reply_count == 1 ? 'y' : 'ies') . '</span>';
        }
        if ($thread_depth > 0 && $mode == 'threaded') {
            echo '</span>';
        }
        echo '</td>';
        echo '</tr>';
        
        // Full Content
        if ($mode == 'full') {
             echo '<tr><td colspan="6" class="p-3 bg-white">';
             echo '<div class="border rounded p-3 bg-light">';
             // Tags
             if (!empty($page['tags'])) {
                 $tag_list = array_map('trim', explode(',', $page['tags']));
                 echo '<div class="mb-2">';
                 foreach ($tag_list as $t) {
                     if ($t !== '') echo '<span class="badge elog-tag me-1" data-tag="' . hsc(strtolower($t)) . '">' . hsc($t) . '</span>';
                 }
                 echo '</div>';
             }
             // Render content without metadata headers (Type, Category, Tags, Subject)
             $raw = elog_get_entry_data($page['full_id'])['wikitext'];
             echo '<div class="elog-full-entry-body">';
             echo p_render('xhtml', p_get_instructions($raw), $info);
             echo '</div>';
             // Attached images
             elog_render_attachments_inline($page['full_id']);
             echo '</div>';
             echo '</td></tr>';
        }
    }
    echo '</tbody></table></div>';
    
    // Pagination Controls
    if ($total_pages > 1) {
        echo '<nav aria-label="Page navigation">';
        echo '<ul class="pagination pagination-sm justify-content-end">';
        
        // Previous
        $prevClass = ($page_num <= 1) ? 'disabled' : '';
        echo '<li class="page-item ' . $prevClass . '">';
        echo '<a class="page-link" href="' . wl($ID, array_merge($_GET, array('page' => $page_num - 1))) . '">Previous</a>';
        echo '</li>';
        
        // Page Numbers
        // Simple range for now, could be improved for many pages
        for ($i = 1; $i <= $total_pages; $i++) {
            $activeClass = ($i == $page_num) ? 'active' : '';
            echo '<li class="page-item ' . $activeClass . '">';
            echo '<a class="page-link" href="' . wl($ID, array_merge($_GET, array('page' => $i))) . '">' . $i . '</a>';
            echo '</li>';
        }
        
        // Next
        $nextClass = ($page_num >= $total_pages) ? 'disabled' : '';
        echo '<li class="page-item ' . $nextClass . '">';
        echo '<a class="page-link" href="' . wl($ID, array_merge($_GET, array('page' => $page_num + 1))) . '">Next</a>';
        echo '</li>';
        
        echo '</ul></nav>';
    }
}


/** Entries use decimal page numbers within a logbook. */
function elog_is_log_entry($id) {
    return getNS($id) !== false && ctype_digit(noNS($id));
}

/** Parse only the leading metadata block. Body lines may contain the same labels. */
function elog_get_entry_data($id) {
    $source = rawWiki($id);
    $raw = str_replace(["\r\n", "\r"], "\n", $source);
    $data = ['type' => 'General', 'category' => 'General', 'tags' => '', 'author' => '',
        'subject' => '', 'reply_to' => '', 'root_plots' => '', 'source_digest' => hash('sha256', $source)];
    $fields = ['type' => 'type', 'category' => 'category', 'tags' => 'tags', 'author' => 'author',
        'subject' => 'subject', 'replyto' => 'reply_to', 'rootplots' => 'root_plots'];
    $lines = explode("\n", $raw);
    $i = 0;
    while (isset($lines[$i]) && preg_match('/^([a-z]+):[ \t]*(.*)$/i', $lines[$i], $match)) {
        $key = strtolower($match[1]);
        if (!isset($fields[$key])) break;
        $data[$fields[$key]] = trim($match[2]);
        $i++;
    }
    $data['wikitext'] = implode("\n", array_slice($lines, $i));
    $data['content'] = $data['wikitext'];
    if (preg_match('/^\n*======[ \t]*(.*?)[ \t]*======\h*(?:\n\n?|$)/', $data['wikitext'], $heading)) {
        if ($data['subject'] === '') $data['subject'] = trim($heading[1]);
        $data['content'] = substr($data['wikitext'], strlen($heading[0]));
    }
    return $data;
}

/**
 * Render thread context (parent chain + direct replies) for a log entry
 */
function elog_render_thread_context($id) {
    if (!elog_is_log_entry($id)) return;

    $ns = getNS($id);
    $current_num = noNS($id);
    $entry_data = elog_get_entry_data($id);

    // Build ancestor chain (walk up ReplyTo)
    $ancestors = [];
    $visited = [$current_num => true];
    $parent_num = $entry_data['reply_to'];
    $depth = 0;
    while (!empty($parent_num) && $depth < 10) {
        if (isset($visited[$parent_num])) break; // cycle prevention
        $visited[$parent_num] = true;
        $parent_id = $ns . ':' . $parent_num;
        if (!ctype_digit($parent_num) || auth_quickaclcheck($parent_id) < AUTH_READ || !page_exists($parent_id)) break;
        $pdata = elog_get_entry_data($parent_id);
        array_unshift($ancestors, [
            'id' => $parent_num,
            'full_id' => $parent_id,
            'subject' => $pdata['subject'],
            'reply_to' => $pdata['reply_to']
        ]);
        $parent_num = $pdata['reply_to'];
        $depth++;
    }

    $replies = [];
    foreach (elog_entry_ids($ns) as $child_id) {
        if ($child_id === $id) continue;
        $child = elog_get_entry_data($child_id);
        if ($child['reply_to'] !== $current_num) continue;
        $meta = p_get_metadata($child_id);
        $replies[] = [
            'id' => noNS($child_id),
            'full_id' => $child_id,
            'subject' => $child['subject'] ?: noNS($child_id),
            'author' => elog_meta_author($meta, $child['author']),
            'date' => $meta['date']['created'] ?? filemtime(wikiFN($child_id))
        ];
    }
    usort($replies, function ($a, $b) { return $a['date'] <=> $b['date']; });

    if (empty($ancestors) && empty($replies)) return;

    echo '<div class="card mb-3 shadow-sm thread-context-card">';
    echo '<div class="card-header bg-light py-2"><strong>Thread</strong></div>';
    echo '<div class="card-body p-2">';

    // Ancestor chain
    if (!empty($ancestors)) {
        foreach ($ancestors as $i => $anc) {
            $indent = str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;', $i);
            $connector = ($i > 0) ? '<span class="text-muted">└</span> ' : '';
            echo '<div class="small">' . $indent . $connector;
            echo '<a href="' . wl($anc['full_id']) . '">#' . hsc($anc['id']) . '</a> — ';
            echo '<a href="' . wl($anc['full_id']) . '">' . hsc($anc['subject']) . '</a>';
            echo '</div>';
        }
        // Current entry
        $indent = str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;', count($ancestors));
        echo '<div class="small fw-bold">' . $indent . '<span class="text-muted">└</span> ';
        echo '#' . hsc($current_num) . ' — ' . hsc($entry_data['subject']);
        echo ' <span class="badge bg-secondary">current</span>';
        echo '</div>';
    }

    // Direct replies
    if (!empty($replies)) {
        if (!empty($ancestors)) echo '<hr class="my-2">';
        echo '<div class="small text-muted mb-1"><strong>Replies (' . count($replies) . '):</strong></div>';
        foreach ($replies as $rep) {
            echo '<div class="small ms-3">';
            echo '<span class="text-muted">└</span> ';
            echo '<a href="' . wl($rep['full_id']) . '">#' . hsc($rep['id']) . '</a> — ';
            echo '<a href="' . wl($rep['full_id']) . '">' . hsc($rep['subject']) . '</a>';
            echo ' <span class="text-muted">by ' . hsc($rep['author']) . ', ' . date('Y-m-d H:i', $rep['date']) . '</span>';
            echo '</div>';
        }
    }

    echo '</div></div>';
}

/**
 * Whether the current request comes from a logged-in user.
 */
function elog_is_logged_in() {
    global $INPUT;
    return !blank($INPUT->server->str('REMOTE_USER'));
}

/**
 * Whether the current user may post (new entry, reply, attachment upload) in a logbook.
 * Posting needs a login and create rights in the logbook namespace.
 * checkSecurityToken() alone is not enough: it always passes for anonymous requests.
 */
function elog_can_post($ns) {
    global $conf;
    $ns = cleanID((string)$ns);
    if ($ns === '') return false;
    if (!elog_is_logged_in()) return false;
    $top = explode(':', $ns, 2)[0];
    return in_array($top, elog_get_logbooks(), true)
        && is_dir(dirname(wikiFN($ns . ':' . $conf['start'])))
        && auth_quickaclcheck($ns . ':*') >= AUTH_CREATE;
}

function elog_can_upload($ns) {
    return elog_can_post($ns) && auth_quickaclcheck(cleanID($ns) . ':*') >= AUTH_UPLOAD;
}

function elog_root_temp_suffix($name) {
    $prefix = 'temp_' . elog_temp_user_key() . '_';
    if (basename($name) !== $name || strpos($name, $prefix) !== 0) return '';
    $tail = substr($name, strlen($prefix));
    if (!preg_match('/^([0-9]+)_(.+\.root)$/i', $tail, $m) || cleanID($m[2]) !== $m[2]) return '';
    return $m[1] . '_0_' . $m[2];
}

function elog_upload_precheck($ns) {
    if ((empty($_FILES['log_images']['name'][0]) && trim((string)($_POST['root_temp_files'] ?? '')) === '') || elog_can_upload($ns)) return true;
    msg('You do not have permission to upload attachments. Copy your text before continuing.<br><textarea readonly rows="10" style="width:100%">' . hsc((string)($_POST['log_content'] ?? '')) . '</textarea>', -1);
    return false;
}

/**
 * Whether the current user may change existing entries. Only administrators may.
 */
function elog_can_edit_entries() {
    return elog_is_logged_in() && auth_isadmin();
}

/**
 * Short key that marks temporary uploads of the current user (letters and digits only).
 */
function elog_temp_user_key() {
    global $INPUT;
    return substr(md5((string)$INPUT->server->str('REMOTE_USER')), 0, 10);
}

/**
 * Next free entry number in a logbook: highest number ever used + 1.
 *
 * Numbers of deleted entries are not reused. Attachments are found by their
 * "<number>_" file name prefix, so a reused number would show the deleted
 * entry's files on the new entry. Besides the existing pages this therefore
 * also looks at the change logs and old revisions (both survive a deletion)
 * and at attachment files stored by this template.
 *
 * Call it while holding the logbook lock (see elog_handle_actions) so that two
 * simultaneous posts cannot receive the same number.
 */
function elog_next_entry_number($ns) {
    global $conf;
    $rel = utf8_encodeFN(str_replace(':', '/', $ns));
    $max_id = 0;

    $sources = array(
        array($conf['datadir'] . '/' . $rel, '/^(\d+)\.txt$/'),                 // existing entries
        array($conf['metadir'] . '/' . $rel, '/^(\d+)\.(changes|meta)$/'),      // history, kept after deletion
        array($conf['olddir'] . '/' . $rel, '/^(\d+)\.\d+\.txt(\.gz|\.bz2)?$/'), // old revisions
        array($conf['mediadir'] . '/' . $rel, '/^(\d+)_/'),                     // current and legacy attachments
    );
    foreach ($sources as $source) {
        list($dir, $pattern) = $source;
        if (!is_dir($dir)) continue;
        foreach (scandir($dir) as $file) {
            if (preg_match($pattern, $file, $m)) {
                $val = intval($m[1]);
                if ($val > $max_id) $max_id = $val;
            }
        }
    }
    return $max_id + 1;
}

/** Create a numbered entry while holding the shared per-logbook allocation lock. */
function elog_create_entry($ns, $content, $summary) {
    global $conf;

    $ns = cleanID((string)$ns);
    if ($ns === '' || !elog_can_post($ns)) return false;

    $lock_path = $conf['lockdir'] . '/elog-entry-' . hash('sha256', $ns) . '.lock';
    $lock = @fopen($lock_path, 'c');
    if ($lock === false) return false;
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        return false;
    }

    try {
        $page_id = $ns . ':' . elog_next_entry_number($ns);
        saveWikiText($page_id, $content, $summary);
        clearstatcache();
        return page_exists($page_id) ? $page_id : false;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Prefer the installed versioned assets; older manual installs can use the CDN. */
function elog_frontend_asset_url($path, $fallback) {
    return is_file(DOKU_INC . 'lib/elog-assets/' . $path)
        ? DOKU_BASE . 'lib/elog-assets/' . $path : $fallback;
}

function elog_jsroot_url() {
    return elog_frontend_asset_url('jsroot-7.8.0/modules/main.mjs', 'https://root.cern/js/7.8.0/modules/main.mjs');
}

/** Decode structured references, retaining legacy strings for old entries. */
function elog_parse_root_plots($value) {
    if (strpos($value, 'json:') === 0) {
        $items = json_decode(substr($value, 5), true);
        if (!is_array($items)) return [];
        $result = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                if ($item !== '') $result[] = $item;
            } elseif (is_array($item) && isset($item['suffix'], $item['path'])
                && is_string($item['suffix']) && is_string($item['path'])
                && preg_match('/^[0-9]+_0_.+\.root$/i', $item['suffix'])
                && cleanID($item['suffix']) === $item['suffix'] && strpos($item['suffix'], ':') === false
                && $item['path'] !== '') {
                $result[] = ['suffix' => $item['suffix'], 'path' => $item['path']];
            }
        }
        return $result;
    }
    $value = trim($value);
    if ($value === '') return [];
    // Legacy filenames and object paths can both contain unescaped commas.
    // Keep the source intact until the renderer can identify a single target.
    return [$value];
}

/** Validate structured references before placing them in the metadata line. */
function elog_serialize_root_plots($value) {
    if (strpos($value, 'json:') !== 0) return $value;
    return 'json:' . json_encode(elog_parse_root_plots($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** Serialize the same entry format on creation and administrator correction. */
function elog_form_wikitext($reply_to, $author = '') {
    global $INPUT;
    $post = $INPUT->post;
    $category = $post->str('log_category');
    if ($category === '___new___') $category = $post->str('log_category_new');
    $subject = trim(preg_replace('/[\r\n]+/', ' ', $post->str('log_subject')));
    if ($subject === '') $subject = 'Untitled';
    $fields = [
        'Type' => $post->str('log_type', 'General'), 'Category' => $category,
        'Tags' => $post->str('log_tags_input'), 'Author' => $author,
        'ReplyTo' => $reply_to, 'RootPlots' => elog_serialize_root_plots($post->str('root_plots')), 'Subject' => $subject,
    ];
    $lines = [];
    foreach ($fields as $key => $value) {
        $value = trim(preg_replace('/[\r\n]+/', ' ', $value));
        if ($value !== '' || $key === 'Type' || $key === 'Tags') $lines[] = $key . ': ' . $value;
    }
    return implode("\n", $lines) . "\n====== " . $subject . " ======\n\n" . $post->str('log_content');
}

function elog_handle_actions() {
    global $ID, $conf, $ACT, $INFO, $INPUT;

    $do = $_REQUEST['do'] ?? '';

    if ($do === 'elog_preview') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !elog_can_post(getNS($ID))
            || auth_quickaclcheck($ID) < AUTH_READ || !checkSecurityToken()) {
            http_response_code(403);
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo p_render('xhtml', p_get_instructions($INPUT->post->str('log_content')), $info);
        exit;
    }

    // 1. Show New Log Form
    if ($do == 'newlog') {
        if (!elog_can_post(getNS($ID))) {
            msg('Log in with posting rights to create a log entry.', -1);
            return;
        }
        $ACT = 'newlog_form';
        return;
    }

    // 1b. Show Reply Form
    if ($do == 'reply' && elog_is_log_entry($ID)) {
        if (!page_exists($ID) || auth_quickaclcheck($ID) < AUTH_READ || !elog_can_post(getNS($ID))) {
            return;
        }
        $ACT = 'reply_form';
        return;
    }

    // 1c. Show "Add Attachment" form (append-only: files are added, the entry text is not changed)
    if ($do == 'attach' && elog_is_log_entry($ID) && page_exists($ID)) {
        if (auth_quickaclcheck($ID) < AUTH_READ || !elog_can_upload(getNS($ID))) {
            msg('Log in with upload rights to add attachments.', -1);
            return;
        }
        $ACT = 'attach_form';
        return;
    }

    // 1d. Save added attachments
    if ($do == 'attach_save') {
        $real_id = cleanID(trim($_POST['real_id'] ?? ''));
        if (empty($real_id) || !elog_is_log_entry($real_id) || !page_exists($real_id)) return;
        if (auth_quickaclcheck($real_id) < AUTH_READ || !elog_can_upload(getNS($real_id))) {
            msg('Log in with posting rights to add attachments.', -1);
            return;
        }
        if (!checkSecurityToken()) return;

        $stored = elog_handle_image_upload($real_id, noNS($real_id));
        if ($stored > 0) {
            msg($stored . ' attachment(s) added.', 1);
        } else {
            msg('No attachment was added.', -1);
        }
        send_redirect(wl($real_id, '', true, '&'));
    }

    // 2. Intercept Edit for Log Entries (administrators only)
    if ($do == 'edit' && elog_is_log_entry($ID)) {
        if (!elog_can_edit_entries()) {
            return;
        }
        $ACT = 'edit_form';
        return;
    }

    // 3. Save New Log
    if ($do == 'newlog_save') {
        $ns = getNS($ID);
        if (empty($ns)) {
             msg("Error: No namespace selected.", -1);
             return;
        }
        if (!elog_can_post($ns)) {
            msg('Log in with posting rights to create a log entry.', -1);
            return;
        }
        if (!checkSecurityToken()) return;

        if (!elog_upload_precheck($ns)) return;
        $reply_to = trim($INPUT->post->str('log_reply_to'));
        if ($reply_to !== '') {
            $reply_id = $ns . ':' . $reply_to;
            if (!ctype_digit($reply_to) || !page_exists($reply_id) || auth_quickaclcheck($reply_id) < AUTH_READ) {
                msg('The entry being replied to is unavailable.', -1);
                return;
            }
        }

        $content = elog_form_wikitext($reply_to);
        $page_id = elog_create_entry($ns, $content, 'New Log Entry');
        if ($page_id === false) {
            msg('Could not save the log entry.', -1);
            return;
        }
        $entry_num = noNS($page_id);

        // Handle Images (Creation)
        elog_handle_image_upload($page_id, $entry_num);

        // Rename TEMP_ ROOT files to permanent names
        elog_rename_temp_root_files($page_id, $entry_num);

        send_redirect(wl($page_id, '', true, '&'));
    }
    
    // 4. Save Edited Log
    if ($do == 'edit_save') {
        if (!elog_can_edit_entries()) {
            msg('Existing entries can only be changed by an administrator. Use Reply to add a correction.', -1);
            return;
        }
        if (!checkSecurityToken()) return;

        $real_id = cleanID(trim($_POST['real_id'] ?? ''));
        if (empty($real_id) || !elog_is_log_entry($real_id)) return;

        if (!elog_upload_precheck(getNS($real_id))) return;

        $submitted_digest = $_POST['source_digest'] ?? '';
        $lock_path = $conf['lockdir'] . '/elog-edit-' . hash('sha256', $real_id) . '.lock';
        $lock = @fopen($lock_path, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            msg('Could not lock the entry for editing. Copy your changes and try again.<br><textarea readonly rows="10" style="width:100%">' . hsc((string)($_POST['log_content'] ?? '')) . '</textarea>', -1);
            return;
        }

        try {
            clearstatcache();
            $current_source = page_exists($real_id) ? rawWiki($real_id) : null;
            if (!is_string($submitted_digest) || $current_source === null || !hash_equals(hash('sha256', $current_source), $submitted_digest)) {
                msg('This entry changed since you opened the form. Copy your changes and review the current entry before saving again.<br><textarea readonly rows="10" style="width:100%">' . hsc((string)($_POST['log_content'] ?? '')) . '</textarea>', -1);
                return;
            }

            $existing = elog_get_entry_data($real_id);
            $content = elog_form_wikitext($existing['reply_to'], $existing['author']);
            saveWikiText($real_id, $content, "Edited Log Entry");
            clearstatcache();
            if (!page_exists($real_id) || rawWiki($real_id) !== cleanText($content)) {
                msg('Could not save the entry. Copy your changes and try again.<br><textarea readonly rows="10" style="width:100%">' . hsc($INPUT->post->str('log_content')) . '</textarea>', -1);
                return;
            }

            if ($INFO['isadmin'] && !empty($_POST['delete_images'])) {
                require_once DOKU_INC . 'inc/media.php';
                foreach ($_POST['delete_images'] as $del_img) {
                    $del_name = cleanID($del_img);
                    if (strpos($del_name, ':') !== false || strpos($del_name, noNS($real_id) . '_') !== 0) continue;
                    $media_id = getNS($real_id) . ':' . $del_name;
                    if (!is_file(mediaFN($media_id)) || !(media_delete($media_id, AUTH_DELETE) & DOKU_MEDIA_DELETED)) {
                        msg('Could not delete attachment: ' . hsc($del_name), -1);
                    }
                }
            }
            elog_handle_image_upload($real_id, noNS($real_id));
            elog_rename_temp_root_files($real_id, noNS($real_id));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        send_redirect(wl($real_id, '', true, '&'));
    }

    // 5. Upload ROOT file temporarily (AJAX)
    if ($do == 'upload_root_temp') {
        header('Content-Type: application/json');

        if (empty($_FILES['root_file']['name']) || $_FILES['root_file']['error'] != 0) {
            echo json_encode(['success' => false, 'error' => 'No file uploaded']);
            exit;
        }

        // cleanID() removes path elements such as "../" so the upload stays inside the media directory.
        $ns = cleanID(trim($_POST['ns'] ?? ''));
        if (empty($ns)) {
            echo json_encode(['success' => false, 'error' => 'No namespace']);
            exit;
        }
        if (!elog_can_upload($ns)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Not allowed']);
            exit;
        }
        if (!checkSecurityToken()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Invalid security token']);
            exit;
        }

        $filename = basename($_FILES['root_file']['name']);
        if (!preg_match('/\.root$/i', $filename)) {
            echo json_encode(['success' => false, 'error' => 'Not a .root file']);
            exit;
        }

        require_once DOKU_INC . 'inc/media.php';
        $temp_name = 'temp_' . elog_temp_user_key() . '_' . time() . random_int(100000000, 999999999)
            . random_int(100000000, 999999999) . '_' . str_replace(':', '_', cleanID($filename));
        $result = media_save(['name' => $_FILES['root_file']['tmp_name']], $ns . ':' . $temp_name, false,
            auth_quickaclcheck($ns . ':*'), 'copy_uploaded_file');
        if (is_string($result)) {
            echo json_encode(['success' => true, 'filename' => $filename, 'temp_name' => $temp_name,
                'suffix' => elog_root_temp_suffix($temp_name), 'url' => ml($result, '', true, '&')]);
        } else echo json_encode(['success' => false, 'error' => is_array($result) ? $result[0] : 'Upload failed']);
        exit;
    }
}

/**
 * Helper to handle image uploads
 */
function elog_handle_image_upload($page_id, $log_num) {
    require_once DOKU_INC . 'inc/media.php';
    $ns = getNS($page_id);
    $stored = 0;
    foreach (($_FILES['log_images']['name'] ?? []) as $i => $original) {
        if (($_FILES['log_images']['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $name = str_replace(':', '_', cleanID(basename($original)));
        [, $mime] = mimetype($name);
        if (($_FILES['log_images']['error'][$i] ?? 1) !== UPLOAD_ERR_OK || !$mime ||
            !(strpos($mime, 'image/') === 0 || preg_match('/\.root$/i', $name))) {
            msg('Attachment rejected or upload failed: ' . hsc($original), -1); continue;
        }
        $id = $ns . ':' . $log_num . '_' . time() . '_' . random_int(100000000, 999999999)
            . random_int(100000000, 999999999) . '_' . $name;
        $result = media_save(['name' => $_FILES['log_images']['tmp_name'][$i]], $id, false,
            auth_quickaclcheck($ns . ':*'), 'copy_uploaded_file');
        if (is_string($result)) {
            $stored++;
        } else {
            msg('Could not save attachment ' . hsc($id) . ': ' . hsc(is_array($result) ? $result[0] : 'upload failed'), -1);
        }
    }
    return $stored;
}

function elog_rename_temp_root_files($page_id, $log_num) {
    require_once DOKU_INC . 'inc/media.php';
    $ns = getNS($page_id);
    $listed = array_filter(array_map('trim', explode(',', (string)($_POST['root_temp_files'] ?? ''))));
    foreach (array_unique($listed) as $file) {
        $suffix = elog_root_temp_suffix($file);
        $source = mediaFN($ns . ':' . $file);
        if ($suffix !== '' && !is_file($source)) {
            // Older versions wrote some non-ASCII filenames without DokuWiki encoding.
            $legacy = dirname(mediaFN($ns . ':placeholder')) . '/' . $file;
            if (is_file($legacy)) $source = $legacy;
        }
        if ($suffix === '' || !is_file($source)) {
            msg('Could not save staged ROOT attachment: ' . hsc($file) . ' (invalid or missing).', -1);
            continue;
        }
        $id = $ns . ':' . $log_num . '_' . $suffix;
        $result = media_save(['name' => $source], $id, false, auth_quickaclcheck($ns . ':*'), 'copy');
        if (is_string($result)) {
            unlink($source);
        } else {
            msg('Could not save ROOT attachment ' . hsc($id) . ': ' . hsc(is_array($result) ? $result[0] : 'upload failed'), -1);
        }
    }

    // Keep abandoned drafts for seven days, including drafts made before this upgrade.
    $dir = dirname(mediaFN($ns . ':placeholder'));
    if (is_dir($dir)) {
        $expiry = time() - 7 * 86400;
        foreach (new DirectoryIterator($dir) as $temp) {
            if ($temp->isFile() && preg_match('/^temp_[a-f0-9]{10}_[0-9]+_.+\.root$/i', $temp->getFilename())
                && $temp->getMTime() < $expiry) {
                @unlink($temp->getPathname());
            }
        }
    }
}


/**
 * Render the Log Form (New or Edit)
 */
function elog_render_log_form($ns, $categories, $tags, $mode='new', $data=[]) {
    global $ID;
    
    // Defaults
    $def_type = $data['type'] ?? 'General';
    $def_cat = $data['category'] ?? 'General';
    $subject = $data['subject'] ?? '';
    $content = $data['content'] ?? '';
    
    // Determine Action
    if ($mode == 'edit') {
        $page_title = "Edit Log Entry";
        $btn_text = "Save Changes";
        
        $do_action = 'edit_save';
    } else {
        $page_title = "Create New Log Entry";
        $btn_text = "Create Log";
        
        $do_action = 'newlog_save';
    }
    
    $action_url = wl($ID);

    // Define standard types
    $types = ['General', 'Shift Summary', 'Maintenance', 'Error/Fault', 'Standard Run', 'Calibration', 'Test'];
    
    sort($categories);
    sort($tags);
    
    echo '<div class="card shadow-sm">';
    echo '<div class="card-header bg-primary text-white">' . hsc($page_title) . '</div>';
    echo '<div class="card-body">';
    
    echo '<form action="'.$action_url.'" method="post" class="mt-3" enctype="multipart/form-data" id="log_form">';
    echo '<input type="hidden" name="do" value="' . $do_action . '" />';
    echo '<input type="hidden" name="real_id" value="' . $ID . '" />'; // Keep real ID for edit save
    if ($mode == 'edit') {
        echo '<input type="hidden" name="source_digest" value="' . hsc($data['source_digest']) . '" />';
    }
    echo '<input type="hidden" name="sectok" value="'.getSecurityToken().'" />';
    $reply_to_val = $data['reply_to'] ?? '';
    echo '<input type="hidden" name="log_reply_to" value="' . hsc($reply_to_val) . '" />';

    if (!empty($reply_to_val)) {
        $parent_ns = $ns ?? getNS($ID);
        $parent_id = $parent_ns . ':' . $reply_to_val;
        $parent_subject = '';
        if (ctype_digit((string)$reply_to_val) && auth_quickaclcheck($parent_id) >= AUTH_READ && page_exists($parent_id)) {
            $parent_data = elog_get_entry_data($parent_id);
            $parent_subject = $parent_data['subject'];
        }
        echo '<div class="alert alert-info py-2 mb-3">';
        echo '<strong>Replying to:</strong> <a href="' . wl($parent_id) . '">#' . hsc($reply_to_val) . '</a>';
        if (!empty($parent_subject)) echo ' — ' . hsc($parent_subject);
        echo '</div>';
    }
    
    // Row 1: Type & Category
    echo '<div class="row mb-3">';
    
    // Type
    echo '<div class="col-md-6">';
    echo '<label for="log_type" class="form-label fw-bold">Type</label>';
    echo '<select class="form-select" id="log_type" name="log_type">';
    if ($def_type !== '' && !in_array($def_type, $types, true)) $types[] = $def_type;
    foreach ($types as $t) {
        $sel = ($t == $def_type) ? 'selected' : '';
        echo '<option value="' . hsc($t) . '" '.$sel.'>' . hsc($t) . '</option>';
    }
    echo '</select>';
    echo '</div>';
    
    // Category
    echo '<div class="col-md-6">';
    echo '<label for="log_category" class="form-label fw-bold">Category</label>';
    echo '<select class="form-select" id="log_category" name="log_category" onchange="toggleNewCategory(this)">';
    if ($def_cat !== '' && !in_array($def_cat, $categories, true)) $categories[] = $def_cat;
    $none_sel = empty($def_cat) ? 'selected' : '';
    echo '<option value="" '.$none_sel.'>-- None --</option>';
    foreach ($categories as $cat) {
         if (empty($cat)) continue;
         $sel = ($cat == $def_cat) ? 'selected' : '';
         echo '<option value="' . hsc($cat) . '" '.$sel.'>' . hsc($cat) . '</option>';
    }
    echo '<option value="___new___">-- Add New --</option>';
    echo '</select>';
    echo '<input type="text" class="form-control mt-2 d-none" id="log_category_new" name="log_category_new" placeholder="Enter new category name">';
    echo '</div>';
    
    echo '</div>'; // End Row 1
    
    // Subject
    echo '<div class="mb-3">';
    echo '<label for="log_subject" class="form-label fw-bold">Subject</label>';
    echo '<input type="text" class="form-control" id="log_subject" name="log_subject" value="'.hsc($subject).'" required>';
    echo '</div>';
    
    // Tags (Chips UI)
    echo '<div class="mb-3 position-relative">';
    echo '<label for="log_tags_input" class="form-label fw-bold">Tags</label>';
    echo '<div class="form-control p-2" id="tags_container" style="min-height: 38px; display: flex; flex-wrap: wrap; gap: 5px; align-items: center;" onclick="document.getElementById(\'log_tags_input\').focus()">';
    echo '<input type="text" id="log_tags_input" style="border: none; outline: none; flex-grow: 1; min-width: 100px;" placeholder="Type tags here..." autocomplete="off">';
    echo '</div>';
    echo '<input type="hidden" name="log_tags_input" id="log_tags_hidden" value="' . hsc($data['tags'] ?? '') . '">';
    
    // Suggestions
    echo '<div id="tags_suggestions" class="list-group position-absolute shadow-sm" style="display:none; z-index: 1000; width: 300px; max-height: 200px; overflow-y: auto;"></div>';
    
    echo '<div class="mt-2">';
    echo '<small class="text-muted">Available Tags (click to add):</small><br>';
    echo '<div id="available_tags_list">';
    foreach ($tags as $tag) {
        echo '<button type="button" class="badge elog-tag border-0 me-1 tag-suggestion" data-tag="' . hsc(strtolower($tag)) . '" onclick="addTag(this.textContent)">' . hsc($tag) . '</button>';
    }
    echo '</div>';
    echo '</div>';
    echo '</div>';
    
    // Existing Images (Edit Mode Only by Logic in Handler, but we render upload field always)
    // If edit mode, show current attachments
    if ($mode == 'edit') {
        global $INFO;
        echo '<div class="mb-3">';
        echo '<label class="form-label fw-bold">Current Images</label>';
        elog_render_attachments($ID, $INFO['isadmin']); 
        if ($INFO['isadmin']) {
             echo '<div class="mt-2 text-warning small"><i class="bi bi-exclamation-triangle"></i> Checked attachments will be removed when you save.</div>';
        }
        echo '</div>';
    }
    
    // CSS for Drop Zone
    echo '<style>
        .upload-drop-zone {
            border: 2px dashed #ccc;
            border-radius: 5px;
            padding: 30px;
            text-align: center;
            color: #aaa;
            cursor: pointer;
            transition: all 0.2s;
            background: #f9f9f9;
        }
        .upload-drop-zone:hover, .upload-drop-zone.drag-over {
            border-color: #0d6efd;
            background: #e9f2ff;
            color: #0d6efd;
        }
        .file-preview-item {
            display: flex;
            align-items: center;
            justify-content: auto;
            background: #fff;
            border: 1px solid #ddd;
            padding: 5px 10px;
            margin-bottom: 5px;
            border-radius: 4px;
        }
        .file-preview-thumb {
            width: 40px;
            height: 40px;
            object-fit: cover;
            margin-right: 10px;
            border-radius: 3px;
        }
    </style>';

    $can_upload = elog_can_upload($ns);
    // Images Drop Zone
    echo '<div class="mb-3"' . ($can_upload ? '' : ' hidden') . '>';
    echo '<label class="form-label fw-bold">Add Images' . ($mode=='edit'?' (Append)':'') . '</label>';
    
    // The actual input (hidden)
    echo '<input type="file" class="d-none" name="log_images[]" id="log_images" multiple accept="image/*,.root">';
    
    // The Visual Drop Zone
    echo '<div id="drop_zone" class="upload-drop-zone">';
    echo '<i class="bi bi-cloud-upload" style="font-size: 2rem;"></i><br>'; // Bootstrap Icon if available, or text
    echo '<span class="fw-bold">Drag & Drop images here</span><br>';
    echo '<small>or click to browse</small>';
    echo '</div>';
    
    // Preview List
    echo '<div id="file_preview_list" class="mt-2"></div>';
    echo '</div>';

    // ROOT File Browser Section
    echo '<div class="mb-3">';
    echo '<label class="form-label fw-bold">ROOT File Plots</label>';

    // Upload ROOT File button + hidden input
    echo '<div class="mb-2"' . ($can_upload ? '' : ' hidden') . '>';
    echo '<input type="file" class="d-none" id="root_file_input" accept=".root">';
    echo '<button type="button" class="btn btn-sm btn-outline-success" id="root_upload_btn" onclick="document.getElementById(\'root_file_input\').click();">';
    echo '<span>📊</span> Upload ROOT File</button>';
    echo '<span id="root_upload_status" class="ms-2 small text-muted"></span>';
    echo '</div>';

    // ROOT File Browser Card (initially hidden)
    echo '<div id="root_browser_card" class="card mb-2" style="display:none;">';
    echo '<div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">';
    echo '<span id="root_browser_filename" class="fw-bold small"></span>';
    echo '<button type="button" class="btn-close btn-sm" onclick="document.getElementById(\'root_browser_card\').style.display=\'none\';"></button>';
    echo '</div>';
    echo '<div class="card-body p-2">';
    echo '<div id="root_tree_view" style="max-height:300px; overflow-y:auto; font-size:0.85rem;"></div>';
    echo '</div>';
    echo '</div>';

    // Selected Plots Area
    echo '<div id="root_selected_plots" class="mb-2"></div>';

    // Hidden input for form submission
    echo '<input type="hidden" name="root_plots" id="root_plots_hidden" value="' . hsc($data['root_plots'] ?? '') . '">';
    // Temporary ROOT files uploaded by this form; only these are attached when the entry is saved.
    echo '<input type="hidden" name="root_temp_files" id="root_temp_files_hidden" value="">';
    echo '</div>';

    echo '<div class="mb-3" id="elog_editor">';
    echo '<label for="wiki__text" class="form-label fw-bold">Content</label>';
    echo '<div id="tool__bar" class="tool__bar"></div>';
    echo '<textarea class="form-control" id="wiki__text" name="log_content" rows="10" placeholder="Write your log here...">' . hsc($content) . '</textarea>';
    echo '<button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="elog_preview_button">Preview</button>';
    echo '<div id="elog_preview" class="mt-2" aria-live="polite"></div>';
    echo '</div>';

    echo '<div class="d-flex justify-content-between">';
    echo '<a href="' . wl($ID) . '" class="btn btn-secondary" onclick="window.onbeforeunload = null;">Cancel</a>';
    echo '<button type="submit" class="btn btn-primary">' . $btn_text . '</button>';
    echo '</div>';
    
    echo '</form>';
    echo '</div></div>';
    
    echo '<script type="application/json" id="elog_form_data">' . json_encode([
        'tags' => array_values($tags),
        'rootPlots' => elog_parse_root_plots($data['root_plots'] ?? ''),
        'namespace' => $ns,
        'uploadUrl' => wl($ID, ['do' => 'upload_root_temp'], false, '&'),
        'jsrootUrl' => elog_jsroot_url(),
    ], JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) . '</script>';

    echo <<<'EOT'
<script>
        var formConfig = JSON.parse(document.getElementById("elog_form_data").textContent);
        // Track unsaved changes, including changes made with the toolbar.
        var isDirty = false;
        document.getElementById("log_form").addEventListener("change", function() { isDirty = true; });
        document.getElementById("log_form").addEventListener("input", function() { isDirty = true; });
        
        window.onbeforeunload = function() {
            if (isDirty) return "Unsaved changes. Leave?";
        };

        var bodyInput = document.getElementById("wiki__text");
        var previewButton = document.getElementById("elog_preview_button");
        previewButton.addEventListener("click", async function() {
            var preview = document.getElementById("elog_preview");
            var params = new URLSearchParams({
                do: "elog_preview", sectok: document.querySelector("#log_form [name=sectok]").value,
                log_content: bodyInput.value
            });
            previewButton.disabled = true;
            try {
                var response = await fetch(document.getElementById("log_form").action, {method: "POST", body: params});
                if (!response.ok) throw new Error("HTTP " + response.status);
                preview.innerHTML = await response.text();
            } catch (error) {
                preview.textContent = "Could not preview this entry: " + error.message;
            } finally {
                previewButton.disabled = false;
            }
        });

        var pendingRootUploads = 0;
        document.getElementById("log_form").addEventListener("submit", function(event) {
            if (pendingRootUploads) {
                event.preventDefault();
                document.getElementById("root_upload_status").textContent = "Wait for the ROOT upload to finish, then save.";
                return;
            }
            tagInput.value.split(",").forEach(addTag);
            isDirty = false;
        });

        function toggleNewCategory(select) {
            var input = document.getElementById("log_category_new");
            if (select.value === "___new___") {
                input.classList.remove("d-none");
                input.focus();
            } else {
                input.classList.add("d-none");
            }
        }
        
        // --- Tags Logic ---
        var existingTags = formConfig.tags;
        var tagInput = document.getElementById("log_tags_input");
        var tagsContainer = document.getElementById("tags_container");
        var hiddenInput = document.getElementById("log_tags_hidden");
        var currentTags = hiddenInput.value.split(",").map(function(t) { return t.trim(); }).filter(Boolean);
        var suggestionsBox = document.getElementById("tags_suggestions");

        function removeButton(label, onClick) {
            var button = document.createElement("button");
            button.type = "button";
            button.className = "btn-close ms-1";
            button.setAttribute("aria-label", label);
            button.addEventListener("click", onClick);
            return button;
        }
        
        function updateHiddenInput() {
            hiddenInput.value = currentTags.join(", ");
        }
        function renderChips() {
            var chips = tagsContainer.querySelectorAll(".tag-chip");
            chips.forEach(function(chip) { chip.remove(); });
            currentTags.forEach(function(tag) {
                var chip = document.createElement("span");
                chip.className = "tag-chip badge elog-tag me-1 d-flex align-items-center";
                chip.dataset.tag = tag.toLowerCase();
                chip.style.fontSize = "0.9em";
                chip.textContent = tag;
                chip.appendChild(removeButton("Remove tag " + tag, function() { removeTag(tag); }));
                tagsContainer.insertBefore(chip, tagInput);
            });
            updateHiddenInput(); 
        }
        function addTag(tag) {
            tag = tag.trim(); if (!tag) return;
            if (currentTags.includes(tag)) { tagInput.value = ""; return; }
            currentTags.push(tag); renderChips(); isDirty = true;
            tagInput.value = ""; suggestionsBox.style.display = "none";
        }
        window.removeTag = function(tag) {
            isDirty = true;
            currentTags = currentTags.filter(function(t) { return t !== tag; });
            renderChips();
        };
        tagInput.addEventListener("keydown", function(e) {
            if (e.key === "Enter" || e.key === ",") {
                e.preventDefault(); addTag(this.value.replace(",", ""));
            } else if (e.key === "Backspace" && this.value === "" && currentTags.length > 0) {
                var lastTag = currentTags[currentTags.length - 1]; removeTag(lastTag); this.value = lastTag; e.preventDefault(); 
            }
        });
        tagInput.addEventListener("input", function() {
            var val = this.value.toLowerCase();
            if (!val) { suggestionsBox.style.display = "none"; return; }
            var matches = existingTags.filter(function(t) { return t.toLowerCase().includes(val); });
            if (matches.length > 0) {
                suggestionsBox.innerHTML = "";
                matches.forEach(function(match) {
                    var item = document.createElement("a");
                    item.className = "list-group-item list-group-item-action";
                    item.href = "#";
                    var chip = document.createElement("span");
                    chip.className = "badge elog-tag";
                    chip.dataset.tag = match.toLowerCase();
                    chip.textContent = match;
                    item.appendChild(chip);
                    item.onclick = function(e) { e.preventDefault(); addTag(match); };
                    suggestionsBox.appendChild(item);
                });
                suggestionsBox.style.top = (tagsContainer.offsetTop + tagsContainer.offsetHeight) + "px";
                suggestionsBox.style.left = tagsContainer.offsetLeft + "px";
                suggestionsBox.style.width = tagsContainer.offsetWidth + "px";
                suggestionsBox.style.display = "block";
            } else { suggestionsBox.style.display = "none"; }
        });
        tagInput.addEventListener("blur", function() { setTimeout(function() { suggestionsBox.style.display = "none"; }, 200); });
        renderChips(); // Init
        
        // --- Drag & Drop Image Logic ---
        var dropZone = document.getElementById("drop_zone");
        var fileInput = document.getElementById("log_images");
        var previewList = document.getElementById("file_preview_list");
        var dt = typeof DataTransfer === "function" ? new DataTransfer() : null;
        if (!dt) {
            fileInput.classList.remove("d-none");
            dropZone.hidden = true;
        }
        
        // Handle Click
        dropZone.addEventListener("click", function() {
            fileInput.click();
        });
        
        // Handle File Select (via Click)
        fileInput.addEventListener("change", function() {
            if (!dt) return;
            for (var i = 0; i < this.files.length; i++) {
                dt.items.add(this.files[i]);
            }
            updateFiles();
        });
        
        // Handle Drag Over
        dropZone.addEventListener("dragover", function(e) {
            e.preventDefault();
            e.stopPropagation();
            dropZone.classList.add("drag-over");
        });
        
        dropZone.addEventListener("dragleave", function(e) {
            e.preventDefault();
            e.stopPropagation();
            dropZone.classList.remove("drag-over");
        });
        
        // Handle Drop
        dropZone.addEventListener("drop", function(e) {
            e.preventDefault();
            e.stopPropagation();
            dropZone.classList.remove("drag-over");

            var files = e.dataTransfer.files;
            for (var i = 0; i < files.length; i++) {
                if (files[i].type.startsWith("image/") || files[i].name.toLowerCase().endsWith(".root")) {
                    dt.items.add(files[i]);
                }
            }
            updateFiles();
        });
        
        function updateFiles() {
            fileInput.files = dt.files; // Sync input
            renderPreview();
            isDirty = true;
        }
        
        function renderPreview() {
            previewList.innerHTML = "";
            var files = dt.files;

            if (files.length === 0) return;

            for (var i = 0; i < files.length; i++) {
                var file = files[i];
                var div = document.createElement("div");
                div.className = "file-preview-item";

                // For .root files, show file icon instead of thumbnail
                if (file.name.toLowerCase().endsWith(".root")) {
                    var icon = document.createElement("div");
                    icon.className = "file-preview-thumb d-flex align-items-center justify-content-center bg-light border";
                    icon.innerHTML = "<span style=\'font-size:18px;\'>📊</span>";
                    div.appendChild(icon);
                } else {
                    // Thumbnail for images
                    var img = document.createElement("img");
                    img.className = "file-preview-thumb";
                    img.file = file;
                    div.appendChild(img);

                    // Read File for Thumb (only for images)
                    var reader = new FileReader();
                    reader.onload = (function(aImg) { return function(e) { aImg.src = e.target.result; }; })(img);
                    reader.readAsDataURL(file);
                }

                // Name & Size
                var info = document.createElement("div");
                info.style.flexGrow = "1";
                info.textContent = file.name + " (" + (file.size / 1024).toFixed(1) + " KB)";
                div.appendChild(info);

                // Remove Button
                var btn = document.createElement("button");
                btn.className = "btn btn-sm btn-outline-danger";
                btn.innerHTML = "&times;";
                btn.type = "button"; // Prevent submit
                (function(index) {
                     btn.onclick = function(e) {
                         e.stopPropagation(); // Prevent dropZone click
                         dt.items.remove(index);
                         updateFiles();
                     };
                })(i);
                div.appendChild(btn);

                previewList.appendChild(div);
            }
        }

        // --- ROOT File Browser Logic ---
        var rootSelectedPlots = formConfig.rootPlots;
        var rootNs = formConfig.namespace;

        // Initialize from existing data (edit mode)
        if (rootSelectedPlots.length) renderSelectedPlots();

        document.getElementById('root_file_input').addEventListener('change', function() {
            var file = this.files[0];
            if (!file || !file.name.toLowerCase().endsWith(".root")) return;

            var statusEl = document.getElementById('root_upload_status');
            statusEl.textContent = 'Uploading ' + file.name + '...';
            statusEl.className = 'ms-2 small text-info';

            var formData = new FormData();
            formData.append('root_file', file);
            formData.append('ns', rootNs);
            formData.append('sectok', document.querySelector('#log_form [name=sectok]').value);

            // Determine upload URL
            var uploadUrl = formConfig.uploadUrl;
            pendingRootUploads++;

            fetch(uploadUrl, {
                method: 'POST',
                body: formData
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.success) {
                    statusEl.textContent = file.name + ' uploaded.';
                    statusEl.className = 'ms-2 small text-success';
                    isDirty = true;
                    var tempListEl = document.getElementById('root_temp_files_hidden');
                    tempListEl.value = tempListEl.value ? (tempListEl.value + ',' + data.temp_name) : data.temp_name;

                    // Load JSROOT and browse the file
                    loadJSROOTAndBrowse(file.name, data.url, data.suffix);
                } else {
                    statusEl.textContent = 'Error: ' + (data.error || 'Upload failed');
                    statusEl.className = 'ms-2 small text-danger';
                }
            })
            .catch(function(err) {
                statusEl.textContent = 'Upload error: ' + err.message;
                statusEl.className = 'ms-2 small text-danger';
            }).finally(function() { pendingRootUploads--; });

            // Reset input so same file can be re-selected
            this.value = '';
        });

        function loadJSROOTAndBrowse(filename, url, suffix) {
            var browserCard = document.getElementById('root_browser_card');
            var filenameEl = document.getElementById('root_browser_filename');
            var treeView = document.getElementById('root_tree_view');

            filenameEl.textContent = filename;
            treeView.innerHTML = '<div class="text-center py-3"><div class="spinner-border spinner-border-sm text-primary"></div> Loading JSROOT...</div>';
            browserCard.style.display = 'block';

            // Load JSROOT if not loaded (use ES module for zstd support)
            if (typeof JSROOT === 'undefined') {
                import(formConfig.jsrootUrl).then(function(module) {
                    window.JSROOT = module;
                    browseRootFile(filename, url, treeView, suffix);
                }).catch(function(err) {
                    treeView.textContent = 'Failed to load JSROOT library: ' + err;
                });
            } else {
                browseRootFile(filename, url, treeView, suffix);
            }
        }

        function browseRootFile(filename, url, treeView, suffix) {
            treeView.innerHTML = '<div class="text-center py-3"><div class="spinner-border spinner-border-sm text-primary"></div> Reading ROOT file...</div>';

            // Fetch entire file as ArrayBuffer to avoid multi-range request issues
            fetch(url).then(function(resp) {
                if (!resp.ok) throw new Error('HTTP ' + resp.status);
                return resp.arrayBuffer();
            }).then(function(buf) {
                return JSROOT.openFile(buf, filename);
            }).then(function(file) {
                treeView.innerHTML = '';
                var keys = file.fKeys || [];
                renderKeys(file, keys, '', suffix, treeView, 0);
            }).catch(function(err) {
                treeView.textContent = 'Error reading file: ' + err;
            });
        }

        var plottableTypes = ['TH1', 'TH1F', 'TH1D', 'TH1I', 'TH1S', 'TH1C',
                              'TH2', 'TH2F', 'TH2D', 'TH2I', 'TH2S', 'TH2C',
                              'TH3', 'TH3F', 'TH3D', 'TH3I', 'TH3S', 'TH3C',
                              'TProfile', 'TProfile2D', 'TProfile3D',
                              'TGraph', 'TGraphErrors', 'TGraphAsymmErrors',
                              'TMultiGraph', 'TCanvas', 'TPad',
                              'TF1', 'TF2', 'TF3'];

        function isPlottable(className) {
            if (!className) return false;
            return plottableTypes.some(function(t) { return className === t || className.indexOf(t) === 0; });
        }

        function isDirectory(className) {
            if (!className) return false;
            return className === 'TDirectory' || className === 'TDirectoryFile';
        }

        function renderKeys(file, keys, basePath, rootFilename, container, depth) {
            if (!keys || keys.length === 0) {
                container.insertAdjacentHTML('beforeend', '<div class="text-muted small py-1" style="padding-left:' + (depth*16) + 'px;">(empty)</div>');
                return;
            }

            keys.forEach(function(key) {
                var keyName = key.fName;
                var keyClass = key.fClassName;
                var fullPath = basePath ? basePath + '/' + keyName : keyName;
                var div = document.createElement('div');
                div.style.paddingLeft = (depth * 16) + 'px';
                div.className = 'py-1 border-bottom';

                if (isDirectory(keyClass)) {
                    // Directory - expandable
                    var expanded = false;
                    var childContainer = document.createElement('div');
                    childContainer.style.display = 'none';

                    div.textContent = '📁 ' + keyName;
                    div.style.cursor = 'pointer';
                    div.onclick = function(e) {
                        e.stopPropagation();
                        if (!expanded) {
                            expanded = true;
                            childContainer.style.display = 'block';
                            childContainer.innerHTML = '<div class="text-center py-1"><div class="spinner-border spinner-border-sm text-secondary" style="width:1rem;height:1rem;"></div></div>';
                            // Read the directory object to get its fKeys
                            file.readObject(fullPath).then(function(dirObj) {
                                childContainer.innerHTML = '';
                                var subKeys = dirObj.fKeys || [];
                                renderKeys(file, subKeys, fullPath, rootFilename, childContainer, depth + 1);
                            }).catch(function(err) {
                                childContainer.textContent = 'Error: ' + err;
                            });
                        } else {
                            childContainer.style.display = childContainer.style.display === 'none' ? 'block' : 'none';
                        }
                    };

                    container.appendChild(div);
                    container.appendChild(childContainer);
                } else if (isPlottable(keyClass)) {
                    // Plottable object
                    var plotKey = {suffix: rootFilename, path: fullPath};
                    var isSelected = rootPlotIndex(plotKey) !== -1;

                    var span = document.createElement('span');
                    var plotLabel = '📈 ' + keyName + ' (' + keyClass + ')';
                    span.className = isSelected ? 'text-success fw-bold' : 'text-primary';
                    span.textContent = plotLabel + (isSelected ? ' ✓' : '');
                    div.appendChild(span);
                    div.style.cursor = 'pointer';
                    div.onclick = function(e) {
                        e.stopPropagation();
                        togglePlotSelection(plotKey);
                        // Update display
                        var sel = rootPlotIndex(plotKey) !== -1;
                        span.className = sel ? 'text-success fw-bold' : 'text-primary';
                        span.style.cursor = 'pointer';
                        span.textContent = plotLabel + (sel ? ' ✓' : '');
                    };

                    container.appendChild(div);
                } else {
                    // Other object type - show but not clickable
                    div.textContent = '⬜ ' + keyName + ' (' + (keyClass || '?') + ')';
                    container.appendChild(div);
                }
            });
        }

        function rootPlotIndex(plotKey) {
            return rootSelectedPlots.findIndex(function(item) {
                return typeof item === 'object' && item !== null && item.suffix === plotKey.suffix && item.path === plotKey.path;
            });
        }

        function togglePlotSelection(plotKey) {
            var idx = rootPlotIndex(plotKey);
            if (idx === -1) {
                rootSelectedPlots.push(plotKey);
            } else {
                rootSelectedPlots.splice(idx, 1);
            }
            updateRootPlotsHidden();
            renderSelectedPlots();
            isDirty = true;
        }

        function updateRootPlotsHidden() {
            document.getElementById('root_plots_hidden').value = 'json:' + JSON.stringify(rootSelectedPlots);
        }

        function renderSelectedPlots() {
            var container = document.getElementById('root_selected_plots');
            container.innerHTML = '';

            if (rootSelectedPlots.length === 0) return;

            var label = document.createElement('div');
            label.className = 'small text-muted mb-1';
            label.textContent = 'Selected plots (' + rootSelectedPlots.length + '):';
            container.appendChild(label);

            rootSelectedPlots.forEach(function(plotKey, i) {
                var badge = document.createElement('span');
                badge.className = 'badge bg-success me-1 mb-1';
                badge.style.fontSize = '0.8em';
                var plotLabel = typeof plotKey === 'string' ? plotKey : plotKey.suffix + ':' + plotKey.path;
                badge.textContent = plotLabel;
                var removePlotButton = removeButton("Remove plot " + plotLabel, function() { removeRootPlot(i); });
                removePlotButton.classList.add("btn-close-white");
                badge.appendChild(removePlotButton);
                container.appendChild(badge);
            });
        }

        window.removeRootPlot = function(index) {
            rootSelectedPlots.splice(index, 1);
            updateRootPlotsHidden();
            renderSelectedPlots();
            isDirty = true;
        };

    </script>
EOT;
}

/**
 * Render the "Add Attachment" form for an existing entry.
 * It only adds files; the entry text cannot be changed here.
 */
function elog_render_attach_form($id) {
    $subject = p_get_metadata($id, 'title');
    if (empty($subject)) $subject = noNS($id);

    echo '<div class="card shadow-sm">';
    echo '<div class="card-header bg-primary text-white">Add Attachment</div>';
    echo '<div class="card-body">';
    echo '<p class="mb-3">Entry #' . hsc(noNS($id)) . ': <strong>' . hsc($subject) . '</strong></p>';
    echo '<form action="' . wl($id) . '" method="post" enctype="multipart/form-data">';
    echo '<input type="hidden" name="do" value="attach_save" />';
    echo '<input type="hidden" name="real_id" value="' . hsc($id) . '" />';
    echo '<input type="hidden" name="sectok" value="' . getSecurityToken() . '" />';
    echo '<div class="mb-3">';
    echo '<label for="attach_files" class="form-label fw-bold">Files (images or .root)</label>';
    echo '<input type="file" class="form-control" name="log_images[]" id="attach_files" multiple accept="image/*,.root" required>';
    echo '<div class="form-text">Files are added to the entry. The entry text is not changed. Added files can only be removed by an administrator.</div>';
    echo '</div>';
    echo '<div class="d-flex justify-content-between">';
    echo '<a href="' . wl($id) . '" class="btn btn-secondary">Cancel</a>';
    echo '<button type="submit" class="btn btn-primary">Add Attachment</button>';
    echo '</div>';
    echo '</form>';
    echo '</div></div>';
}

/** Return logical attachment names grouped by entry, scanning each namespace once. */
function elog_attachment_files($ns) {
    global $conf;
    static $cache = [];
    if (isset($cache[$ns])) return $cache[$ns];

    $files = [];
    $dir = $conf['mediadir'] . '/' . utf8_encodeFN(str_replace(':', '/', $ns));
    if (is_dir($dir)) {
        foreach (scandir($dir) as $disk_name) {
            if (!is_file($dir . '/' . $disk_name)) continue;
            $name = utf8_decodeFN($disk_name);
            if (!preg_match('/^([0-9]+)_/', $name, $match)) continue;
            $files[$match[1]][] = ['name' => $name, 'mtime' => filemtime($dir . '/' . $disk_name)];
        }
    }
    return $cache[$ns] = $files;
}

function elog_is_image_attachment($name) {
    list(, $mime) = mimetype($name);
    return $mime !== false && strpos($mime, 'image/') === 0;
}

function elog_entry_is_readable($id) {
    return page_exists($id) && auth_quickaclcheck($id) >= AUTH_READ;
}

/** Render attachments for an entry. */
function elog_render_attachments($id, $allow_delete = false) {
    $ns = getNS($id);
    if (!$ns || !elog_entry_is_readable($id)) return;
    $files = elog_attachment_files($ns)[noNS($id)] ?? [];
    if (!$files) return;

    echo '<div class="mt-4"><h5 class="border-bottom pb-2 mb-3">Attachments</h5><div class="d-flex flex-column gap-4">';
    foreach ($files as $file) {
        $name = $file['name'];
        $url = ml($ns . ':' . $name);
        echo '<div class="card shadow-sm"><div class="card-body p-2 text-center bg-light">';
        if (elog_is_image_attachment($name)) {
            echo '<a href="' . $url . '" target="_blank"><img src="' . $url . '" alt="' . hsc($name) . '" class="img-fluid rounded"></a>';
        } else {
            echo '<a href="' . $url . '" class="btn btn-sm btn-outline-primary" download>Download ' . hsc($name) . '</a>';
        }
        echo '</div><div class="card-footer bg-white d-flex justify-content-between align-items-center">';
        echo '<div class="text-truncate" style="max-width: 70%;"><a href="' . $url . '" target="_blank">' . hsc($name) . '</a></div>';
        if ($allow_delete) {
            $check_id = 'del_' . md5($name);
            echo '<div class="form-check form-switch m-0" title="Delete attachment?">';
            echo '<input class="form-check-input" type="checkbox" name="delete_images[]" value="' . hsc($name) . '" id="' . $check_id . '">';
            echo '<label class="form-check-label text-danger" for="' . $check_id . '"><i class="bi bi-trash"></i></label></div>';
        }
        echo '</div></div>';
    }
    echo '</div></div>';
}

/** Render image attachments inline. */
function elog_render_attachments_inline($id) {
    $ns = getNS($id);
    if (!$ns || !elog_entry_is_readable($id)) return;
    $files = array_filter(elog_attachment_files($ns)[noNS($id)] ?? [], function($file) {
        return elog_is_image_attachment($file['name']);
    });
    if (!$files) return;
    echo '<div class="mt-3 pt-3 border-top"><div class="row row-cols-2 row-cols-md-3 row-cols-lg-4 g-2">';
    foreach ($files as $file) {
        $name = $file['name'];
        $media_id = $ns . ':' . $name;
        echo '<div class="col"><a href="' . ml($media_id) . '" target="_blank">';
        echo '<img src="' . ml($media_id, ['w' => 300, 'h' => 300]) . '" alt="' . hsc($name) . '" class="img-fluid rounded shadow-sm" style="width:100%; height:120px; object-fit:cover;"></a></div>';
    }
    echo '</div></div>';
}

/** Render a gallery of images belonging to readable, existing entries. */
function elog_render_gallery($ns) {
    if (!$ns) return;
    $images = [];
    foreach (elog_attachment_files($ns) as $number => $files) {
        $id = $ns . ':' . $number;
        if (!elog_entry_is_readable($id)) continue;
        foreach ($files as $file) {
            if (elog_is_image_attachment($file['name'])) {
                $file['id'] = $id;
                $file['number'] = $number;
                $images[] = $file;
            }
        }
    }
    usort($images, function($a, $b) { return $b['mtime'] <=> $a['mtime']; });
    if (!$images) {
        echo '<div class="alert alert-info">No images found in this logbook.</div>';
        return;
    }
    echo '<div class="row row-cols-2 row-cols-sm-3 row-cols-md-4 row-cols-lg-6 g-3">';
    foreach ($images as $image) {
        $src = ml($ns . ':' . $image['name'], ['w' => 300, 'h' => 300]);
        echo '<div class="col"><div class="card h-100 shadow-sm"><a href="' . wl($image['id']) . '">';
        echo '<img src="' . $src . '" class="card-img-top" alt="' . hsc($image['name']) . '" style="height:150px; object-fit:cover;"></a>';
        echo '<div class="card-footer p-1 text-center small"><a href="' . wl($image['id']) . '" class="text-decoration-none">Log #' . hsc($image['number']) . '</a></div></div></div>';
    }
    echo '</div>';
}

/**
 * Get available logbooks (top-level namespaces)
 * Excludes system namespaces like wiki, playground
 */
function elog_get_logbooks() {
    global $conf;

    // Per-request cache (safe because PHP requests are isolated).
    static $cache = null;
    if ($cache !== null) return $cache;
    
    $dir = $conf['datadir'];
    $logbooks = array();
    
    if (is_dir($dir)) {
        $files = scandir($dir);
        foreach ($files as $file) {
            if ($file == '.' || $file == '..') continue;
            if (!is_dir($dir . '/' . $file)) continue;
            
            // Exclude system namespaces
            if (in_array($file, ['wiki', 'playground', 'help', 'archive'])) continue;
            
            // ACL Check: Skip if user doesn't have READ permission on this namespace
            $book = utf8_decodeFN($file);
            if (auth_quickaclcheck($book . ':' . $conf['start']) < AUTH_READ) continue;
            if (auth_quickaclcheck($book . ':*') < AUTH_READ) continue;
            
            $logbooks[] = $book;
        }
    }
    
    // Sort by modification time (most recent first)
    usort($logbooks, function($a, $b) use ($dir) {
        return filemtime($dir . '/' . utf8_encodeFN($b)) <=> filemtime($dir . '/' . utf8_encodeFN($a));
    });
    
    $cache = $logbooks;
    return $cache;
}

/**
 * Handle Page Deletion (Admin)
 */
function elog_handle_delete_page() {
    global $INFO, $ID;
    
    // Only admins
    if (!$INFO['isadmin']) return;
    
    $do = $_REQUEST['do'] ?? '';
    if ($do == 'delete_page') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
        if (!checkSecurityToken()) return;
        
        global $conf;
        $lock_path = $conf['lockdir'] . '/elog-edit-' . hash('sha256', $ID) . '.lock';
        $lock = @fopen($lock_path, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            msg('Could not lock the page for deletion.', -1);
            return;
        }
        try {
            clearstatcache();
            $current = page_exists($ID) ? rawWiki($ID) : null;
            $digest = $_POST['source_digest'] ?? '';
            if ($current === null || !is_string($digest) || !hash_equals(hash('sha256', $current), $digest)) {
                msg('This page changed since you opened it. Review the current page before deleting.', -1);
                return;
            }
            saveWikiText($ID, '', 'Deleted by Admin');
            clearstatcache();
            if (page_exists($ID)) {
                msg("Could not delete page '$ID'.", -1);
                return;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        msg("Page '$ID' deleted.", 1);
        
        // Redirect logic
        global $conf;
        $ns = getNS($ID);
        // If we deleted a page in a namespace, go to that namespace's start
        if ($ns) {
            send_redirect(wl($ns . ':' . $conf['start']));
        } else {
            send_redirect(wl($conf['start']));
        }
    }
}

/**
 * Handle Logbook Administration (Add)
 */
function elog_handle_logbook_admin() {
    global $conf, $INFO, $ID;
    
    // Only admins can do this
    if (!$INFO['isadmin']) return;
    
    $do = $_REQUEST['do'] ?? '';
    
    if ($do == 'add_logbook') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
        if (!checkSecurityToken()) return;
        
        $name = trim($_POST['new_logbook_name'] ?? '');
        if (strpbrk($name, ':;/') !== false) {
            msg('Logbook names cannot contain namespace separators.', -1);
            return;
        }
        $name = cleanID($name);
        
        if (empty($name)) {
            msg("Logbook name cannot be empty.", -1);
            return;
        }
        if (in_array($name, ['wiki', 'playground', 'help', 'archive', 'data', 'conf', 'bin', 'inc'], true)) {
            msg("Logbook name '$name' is reserved.", -1);
            return;
        }
        
        // Create directory in data/pages
        $page_dir = $conf['datadir'] . '/' . utf8_encodeFN($name);
        if (is_dir($page_dir)) {
            msg("Logbook '$name' already exists.", -1);
            return;
        }
        
        if (!mkdir($page_dir, $conf['dmode'], true)) {
            msg("Failed to create logbook '$name'. Check permissions.", -1);
            return;
        }
        
        saveWikiText($name . ':' . $conf['start'], "====== " . strtoupper($name) . " ======\n\nWelcome to the " . $name . " logbook.", 'Created new logbook');
        clearstatcache();
        if (!page_exists($name . ':' . $conf['start'])) {
            msg("Could not create the start page for logbook '$name'.", -1);
            return;
        }
        
        msg("Logbook '$name' created successfully.", 1);
        send_redirect(wl($conf['start']));
        

    }
}

function elog_root_download_choices($ns, $names, $message) {
    echo '<div class="alert alert-warning">' . hsc($message);
    if ($names) {
        echo '<ul class="mb-0">';
        foreach ($names as $name) {
            echo '<li><a href="' . ml($ns . ':' . $name) . '" download>' . hsc($name) . '</a></li>';
        }
        echo '</ul>';
    }
    echo '</div>';
}

/** Render ROOT plots for an entry or gallery card. */
function elog_render_entry_root_plots($id, $plots) {
    static $plot_number = 0;
    static $loader_added = false;
    $ns = getNS($id);
    $number = noNS($id);
    $files = elog_attachment_files($ns)[$number] ?? [];
    $root_files = [];
    foreach ($files as $file) {
        $name = $file['name'];
        if (!preg_match('/\.root$/i', $name)) continue;
        // Current names include timestamp and index. Older names may have only the entry prefix.
        if (preg_match('/^[0-9]+_[0-9]+_[0-9]+_(.+)$/', $name, $match)) {
            $original = $match[1];
        } else {
            $original = substr($name, strlen($number) + 1);
        }
        $root_files[cleanID($original)][] = $name;
    }

    foreach ($plots as $plot) {
        if (is_array($plot)) {
            $filename = $plot['suffix'];
            $path = $plot['path'];
            $expected = $number . '_' . $filename;
            $matches = [];
            foreach ($files as $file) {
                if ($file['name'] === $expected) $matches[] = $file['name'];
            }
        } else {
            if (preg_match_all('/\.root:/i', $plot) > 1) {
                $names = $root_files ? array_merge(...array_values($root_files)) : [];
                echo '<div><code>' . hsc($plot) . '</code></div>';
                elog_root_download_choices($ns, $names, 'This old plot list has ambiguous separators. Review the original ROOT files.');
                continue;
            }
            if (!preg_match('/^(.+?\.root):(.*)$/i', $plot, $parts)) continue;
            $filename = trim($parts[1]);
            $path = trim($parts[2]);
            if ($filename === '' || $path === '') continue;
            $matches = $root_files[cleanID($filename)] ?? [];
        }
        echo '<div class="mb-3"><div class="small mb-1"><strong>' . hsc($filename) . '</strong> : <code>' . hsc($path) . '</code></div>';
        if (count($matches) !== 1) {
            if (!$matches) {
                echo '<div class="alert alert-warning">The ROOT file for this plot was not found.</div>';
            } else {
                elog_root_download_choices($ns, $matches, 'Several attachments have this filename. Select a file to download it:');
            }
            echo '</div>';
            continue;
        }
        $url = ml($ns . ':' . $matches[0], '', true, '&');
        $plot_id = 'elog_root_plot_' . $plot_number++;
        echo '<div id="' . $plot_id . '" data-elog-root-url="' . hsc($url) . '" data-elog-root-path="' . hsc($path) . '" data-elog-jsroot-module="' . hsc(elog_jsroot_url()) . '" style="min-height:350px; width:100%;">Loading plot...</div></div>';
        if (!$loader_added) {
            $loader_added = true;
            echo <<<'HTML'
<script type="module">
const targets = document.querySelectorAll('[data-elog-root-url]');
import(targets[0].dataset.elogJsrootModule).then(JSROOT => {
    targets.forEach(target => {
        const url = target.dataset.elogRootUrl;
        fetch(url).then(response => {
            if (!response.ok) throw new Error('HTTP ' + response.status);
            return response.arrayBuffer();
        }).then(buffer => JSROOT.openFile(buffer, url))
          .then(file => file.readObject(target.dataset.elogRootPath))
          .then(object => {
              target.textContent = '';
              return JSROOT.draw(target.id, object);
          }).catch(error => { target.textContent = 'Failed to load plot: ' + error.message; });
    });
}).catch(() => {
    targets.forEach(target => { target.textContent = 'Could not load the ROOT plot viewer.'; });
});
</script>
HTML;
        }
    }
}

/** Render ROOT plots for a readable entry. */
function elog_render_root_plots($id) {
    if (!elog_entry_is_readable($id)) return;
    $data = elog_get_entry_data($id);
    if (empty($data['root_plots'])) return;
    echo '<div class="mt-4"><h5 class="border-bottom pb-2 mb-3">ROOT Plots</h5>';
    elog_render_entry_root_plots($id, elog_parse_root_plots($data['root_plots']));
    echo '</div>';
}

/** Render ROOT plots for readable entries in a logbook. */
function elog_render_root_gallery($ns) {
    if (!$ns) return;
    $entries = [];
    foreach (elog_entry_ids($ns) as $id) {
        $data = elog_get_entry_data($id);
        if (empty($data['root_plots'])) continue;
        $meta = p_get_metadata($id);
        $entries[] = [
            'number' => noNS($id),
            'id' => $id,
            'subject' => $data['subject'],
            'date' => $meta['date']['created'] ?? filemtime(wikiFN($id)),
            'plots' => elog_parse_root_plots($data['root_plots']),
        ];
    }
    usort($entries, function($a, $b) { return $b['date'] <=> $a['date']; });
    if (!$entries) {
        echo '<div class="alert alert-info">No ROOT plots found in this logbook.</div>';
        return;
    }
    foreach ($entries as $entry) {
        echo '<div class="card mb-3 shadow-sm"><div class="card-header bg-light py-2">';
        echo '<a href="' . wl($entry['id']) . '" class="text-decoration-none fw-bold">#' . hsc($entry['number']) . '</a> — ' . hsc($entry['subject']);
        echo ' <small class="text-muted ms-2">' . date('Y-m-d H:i', $entry['date']) . '</small></div><div class="card-body p-2">';
        elog_render_entry_root_plots($entry['id'], $entry['plots']);
        echo '</div></div>';
    }
}
