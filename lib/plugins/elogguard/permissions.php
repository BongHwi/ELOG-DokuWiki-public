<?php
/** Permissions shared by the ELOG template and its save guard. */
function elog_can_manage_logbooks() {
    global $INPUT, $USERINFO;
    $user = $INPUT->server->str('REMOTE_USER');
    if ($user === '') return false;
    return auth_isadmin() || auth_isMember('@logbook_manager', $user, $USERINFO['grps'] ?? []);
}

function elog_is_book_start_id($id) {
    global $conf;
    $ns = getNS($id);
    return $ns !== false && strpos($ns, ':') === false && noNS($id) === $conf['start']
        && !in_array($ns, ['wiki', 'playground', 'help', 'archive'], true);
}

function elog_can_manage_book_start($id) {
    return elog_is_book_start_id($id) && elog_can_manage_logbooks() && is_dir(dirname(wikiFN($id)))
        && auth_quickaclcheck($id) >= AUTH_READ && auth_quickaclcheck(getNS($id) . ':*') >= AUTH_READ;
}
