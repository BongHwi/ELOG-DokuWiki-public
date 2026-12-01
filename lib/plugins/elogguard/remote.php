<?php

use dokuwiki\Extension\RemotePlugin;
use dokuwiki\Remote\RemoteException;

class remote_plugin_elogguard extends RemotePlugin
{
    /**
     * Create an entry with a number allocated under the logbook lock.
     *
     * @param string $namespace Logbook namespace
     * @param string $content Complete entry text
     * @param string $summary Change summary
     * @return string Created page ID
     * @throws RemoteException If the entry cannot be created
     */
    public function createEntry($namespace, $content, $summary)
    {
        require_once DOKU_INC . 'lib/tpl/elog/elog_functions.php';

        if (!is_string($namespace) || !is_string($content) || !is_string($summary) || trim($content) === '') {
            throw new RemoteException('Invalid entry arguments', -32602);
        }

        $pageId = elog_create_entry($namespace, $content, $summary);
        if ($pageId === false) {
            throw new RemoteException('Entry could not be created; check logbook permissions and server logs', -32603);
        }
        return $pageId;
    }
}
