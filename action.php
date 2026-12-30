<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
use dokuwiki\File\PageResolver;
use dokuwiki\Logger;

/**
 * DokuWiki Plugin robot404 (Action Component)
 *
 * Answers web crawlers with "404 Not Found" for disallowed actions, hidden pages and pages
 * they may not read, and gives DokuWiki's "Permission Denied" screen a 404 status for everyone.
 *
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 * @author  Ahmet Sacan <ahmetdevel@umich.edu>
 * @author  tracyhatemice <tracyhatemice@users.noreply.github.com>
 */
class action_plugin_robot404 extends ActionPlugin
{
    /** Hard cap on User-Agent bytes inspected by isRobot() */
    private const MAX_USER_AGENT_BYTES = 1024;

    /** @var bool Whether the current detail.php request is for an unreadable media file */
    private bool $detailDenied = false;

    /** @var bool Whether the current detail.php request would be refused to a robot */
    private bool $detailRefusedToRobots = false;

    /** @var array<string, bool> Bounded per-instance cache of isRobot() regex evaluations */
    private array $robotCache = [];

    /** @inheritDoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'handleActPreprocess');
        $controller->register_hook('ACTION_EXPORT_POSTPROCESS', 'BEFORE', $this, 'handleExportPostprocess');
        $controller->register_hook('DETAIL_STARTED', 'BEFORE', $this, 'handleDetailStarted');
        $controller->register_hook('FEED_OPTS_POSTPROCESS', 'BEFORE', $this, 'handleFeedOptsPostprocess');
        $controller->register_hook('TPL_ACT_RENDER', 'BEFORE', $this, 'handleTplActRender');
        // robots we fail to recognize are at least told not to index what they would have been refused
        $controller->register_hook('ACTION_HEADERS_SEND', 'BEFORE', $this, 'handleHeadersSend');
        $controller->register_hook('TPL_METAHEADER_OUTPUT', 'BEFORE', $this, 'handleMetaheaderOutput');
    }

    /**
     * Refuse robots with a bare 404, and answer everyone else's Permission Denied with a 404
     *
     * Runs again for every action DokuWiki falls back to, e.g. "denied" when the ACL check failed.
     * Depending on the aclresponse setting, visitors get the Permission Denied page or the page
     * DokuWiki shows for missing pages (see handleTplActRender()) with a 404 status, or a bare 404
     * like robots.
     *
     * @see https://www.dokuwiki.org/devel:events:ACTION_ACT_PREPROCESS
     * @param Event $event Event object, data is the action name
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleActPreprocess(Event $event, $param)
    {
        global $INFO;

        $this->detailDenied = false;
        $this->detailRefusedToRobots = false;

        $act = act_clean($event->data);

        if ($this->isRobot()) {
            if (
                $this->isHiddenPage()
                || $this->isAclPage()
                || $this->isDisallowedAction($act)
                || ($this->isOldRevisionRequest() && $this->isDisallowedAction('revisions'))
            ) {
                $this->sendVaryUserAgent();
                $this->sendHeader('Cache-Control: private, no-store');
                $this->sendStatus(404);
                $this->terminate();
                return;
            }
        } elseif ($this->isAclPage()) {
            if ($act === 'denied' && $this->getConf('aclresponse') === 'plain') {
                $this->sendVaryUserAgent();
                $this->sendHeader('Cache-Control: private, no-store');
                $this->sendStatus(404);
                $this->terminate();
                return;
            }

            // Hide title & existence on ALL actions (including AUTH_NONE actions
            // like backlink, recent, login, search) so unreadable page headings
            // and existence cannot leak via <title>, youarehere, or tpl_classes().
            $this->hidePageTitle();
            if (is_array($INFO)) {
                $INFO['exists'] = false;
            }
            if ($act === 'denied') {
                $this->sendStatus(404);
            }
            return;
        }

        if ($this->getConf('aclpages')) {
            $this->hideUnreadableAncestors();
        }
    }

    /**
     * Keep the title (first heading) of the current page — and any unreadable
     * ancestor namespace start pages — out of the rest of the request
     *
     * With useheading, DokuWiki names a page by its title in the <title> and in links such as the
     * "You are here" trail, without checking that the visitor may read the page. They look it up in
     * the metadata DokuWiki keeps in memory, so strip the title from that in-memory copy without
     * modifying metadata on disk.
     *
     * @return void
     */
    protected function hidePageTitle(): void
    {
        global $ID, $INFO;

        $this->stripCachedTitle((string)$ID);
        unset($INFO['meta']['title']);
        $this->hideUnreadableAncestors();
    }

    /**
     * Strip in-memory titles for unreadable ancestor namespaces (and root start
     * page) that tpl_youarehere() would otherwise display when useheading is on.
     *
     * @return void
     */
    protected function hideUnreadableAncestors(): void
    {
        global $ID, $conf;

        if (!useHeading('navigation') || empty($conf['youarehere'])) return;

        $resolver = new PageResolver('root');
        $candidates = [];
        $start = trim((string)($conf['start'] ?? ''), ':');
        if ($start !== '') {
            $candidates[] = $start;
        }

        $parts = explode(':', (string)$ID);
        $count = count($parts);
        $ns = '';
        for ($i = 0; $i < $count - 1; $i++) {
            $ns .= $parts[$i] . ':';
            $ancestor = $resolver->resolveId($ns);
            if ($ancestor !== '') {
                $candidates[] = $ancestor;
            }
        }

        foreach (array_unique($candidates) as $ancestor) {
            if ($ancestor !== (string)$ID && page_exists($ancestor) && auth_quickaclcheck($ancestor) < AUTH_READ) {
                $this->stripCachedTitle($ancestor);
            }
        }
    }

    /**
     * Ensure $id's metadata is loaded into $cache_metadata and remove 'title'
     * from the in-memory copy only.
     *
     * @param string $id
     * @return void
     */
    private function stripCachedTitle(string $id): void
    {
        global $cache_metadata;

        if ($id === '') return;
        if (isset($cache_metadata[$id]) && !array_key_exists('title', $cache_metadata[$id]['current'] ?? [])) {
            return;
        }
        if (page_exists($id)) {
            p_get_metadata($id, '', METADATA_RENDER_USING_SIMPLE_CACHE);
        }
        $meta = p_read_metadata($id, true);
        unset($meta['current']['title']);
        $cache_metadata[$id] = $meta;
    }

    /**
     * Show "This topic does not exist yet" instead of the Permission Denied page (aclresponse=notfound)
     *
     * The action stays "denied", so nothing that trusts an action like "show" to mean the page may
     * be read gets to look at it; only the content is replaced, with exactly what DokuWiki prints
     * for a page that does not exist.
     *
     * @see https://www.dokuwiki.org/devel:events:TPL_ACT_RENDER
     * @param Event $event Event object, data is the action name
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleTplActRender(Event $event, $param)
    {
        if ($event->data !== 'denied') return;
        if ($this->getConf('aclresponse') !== 'notfound' || !$this->isAclPage()) return;

        $event->preventDefault();
        echo p_locale_xhtml('newpage');
    }

    /**
     * Protect lib/exe/detail.php against robot crawls, denied media 200s, and $ID leaks
     *
     * detail.php bypasses doku.php actions, so ACTION_ACT_PREPROCESS and ACTION_HEADERS_SEND
     * never run there, and mediainfo() overwrites $INFO['perm'] with the root namespace ACL.
     *
     * @see https://www.dokuwiki.org/devel:events:DETAIL_STARTED
     * @param Event $event Event object
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleDetailStarted(Event $event, $param)
    {
        global $IMG, $ID, $REV, $INFO;

        $this->detailDenied = false;
        $this->detailRefusedToRobots = false;

        $pageDenied = (bool)$this->getConf('aclpages')
            && (string)$ID !== ''
            && auth_quickaclcheck((string)$ID) < AUTH_READ;
        $imgDenied = (bool)$this->getConf('aclpages')
            && (string)$IMG !== ''
            && auth_quickaclcheck(mediaAclPath((string)$IMG)) < AUTH_READ;
        $pageHidden = (string)$ID !== '' && $this->isHiddenPage();
        $disallowed = $this->isDisallowedAction('media')
            || (!empty($REV) && $this->isDisallowedAction('revisions'));
        $refusedToRobots = $imgDenied || $pageDenied || $pageHidden || $disallowed;

        if ($this->isRobot()) {
            if ($refusedToRobots) {
                $this->sendVaryUserAgent();
                $this->sendHeader('Cache-Control: private, no-store');
                $this->sendStatus(404);
                $this->terminate();
            }
            return;
        }

        if ($imgDenied && $this->getConf('aclresponse') === 'plain') {
            $this->detailDenied = true;
            $this->sendVaryUserAgent();
            $this->sendHeader('Cache-Control: private, no-store');
            $this->sendStatus(404);
            $this->terminate();
            return;
        }

        if ($pageDenied) {
            $this->hidePageTitle();
            if (is_array($INFO)) {
                $INFO['exists'] = false;
            }
        } elseif ($this->getConf('aclpages')) {
            $this->hideUnreadableAncestors();
        }

        if ($imgDenied) {
            $this->detailDenied = true;
            $this->sendVaryUserAgent();
            $this->sendHeader('Cache-Control: private, no-store');
            $this->sendStatus(404);
            return;
        }

        if ($refusedToRobots) {
            $this->detailRefusedToRobots = true;
            $this->sendVaryUserAgent();
            $this->sendHeader('Cache-Control: private, no-store');
            $this->sendHeader('X-Robots-Tag: noindex,nofollow');
        }
    }

    /**
     * Add noindex and cache-control headers on export_* responses that bypass ACTION_HEADERS_SEND
     *
     * @see https://www.dokuwiki.org/devel:events:ACTION_EXPORT_POSTPROCESS
     * @param Event $event Event object, data['headers'] is an associative header map
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleExportPostprocess(Event $event, $param)
    {
        if (!$this->isRefusedToRobots()) return;

        if (!isset($event->data['headers']) || !is_array($event->data['headers'])) {
            $event->data['headers'] = [];
        }
        $event->data['headers']['X-Robots-Tag'] = 'noindex,nofollow';
        $event->data['headers']['Cache-Control'] = 'private, no-store';
        $this->mergeVaryHeaderMap($event->data['headers']);
    }

    /**
     * Refuse feeds to robots when the rss action is disallowed for them
     *
     * feed.php does not go through DokuWiki's actions, so ACTION_ACT_PREPROCESS never sees it.
     *
     * @see https://www.dokuwiki.org/devel:events:FEED_OPTS_POSTPROCESS
     * @param Event $event Event object, data holds the feed options
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleFeedOptsPostprocess(Event $event, $param)
    {
        if (!$this->isDisallowedAction('rss')) return;

        $this->sendVaryUserAgent();
        $this->sendHeader('Cache-Control: private, no-store');
        if ($this->isRobot()) {
            $this->sendStatus(404);
            $this->terminate();
            return;
        }
        // feed.php emits public Cache-Control/Pragma after FEED_OPTS_POSTPROCESS;
        // enforce private, no-store right before headers flush in HTTP requests.
        if (!defined('DOKU_UNITTEST') && !headers_sent() && function_exists('header_register_callback')) {
            header_register_callback(static function () {
                header('Cache-Control: private, no-store');
                header_remove('Pragma');
            });
        }
    }

    /**
     * Add X-Robots-Tag and cache-control headers to responses that vary by User-Agent or ACL
     *
     * @see https://www.dokuwiki.org/devel:events:ACTION_HEADERS_SEND
     * @param Event $event Event object, data is the list of headers
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleHeadersSend(Event $event, $param)
    {
        if ($this->isRefusedToRobots()) {
            $event->data[] = 'X-Robots-Tag: noindex,nofollow';
            $this->mergeVaryHeaderList($event->data);
            $event->data[] = 'Cache-Control: private, no-store';
            return;
        }

        if ($this->isAclPage()) {
            $this->mergeVaryHeaderList($event->data);
            $event->data[] = 'Cache-Control: private, no-store';
        }
    }

    /**
     * Make the robots meta tag say noindex,nofollow on pages a robot would have been refused
     *
     * @see https://www.dokuwiki.org/devel:events:TPL_METAHEADER_OUTPUT
     * @param Event $event Event object, data holds the head elements
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleMetaheaderOutput(Event $event, $param)
    {
        global $ACT;

        if ($this->detailDenied || $this->detailRefusedToRobots || $this->isRefusedToRobots()) {
            $this->setRobotsMeta($event->data, 'noindex,nofollow');
            return;
        }

        // For aclresponse=notfound, match a real missing page's robots meta
        // (noindex,follow) and JSINFO.ACT ("show") without changing global $ACT.
        if (
            act_clean($ACT) === 'denied'
            && $this->isAclPage()
            && $this->getConf('aclresponse') === 'notfound'
        ) {
            $this->setRobotsMeta($event->data, 'noindex,follow');
            foreach ($event->data['script'] ?? [] as $key => $script) {
                if (
                    isset($script['_data'])
                    && is_string($script['_data'])
                    && str_contains($script['_data'], 'var JSINFO = ')
                    && str_contains($script['_data'], '"ACT":"denied"')
                ) {
                    $event->data['script'][$key]['_data'] = str_replace(
                        '"ACT":"denied"',
                        '"ACT":"show"',
                        $script['_data']
                    );
                }
            }
        }
    }

    /**
     * Set index/follow directives on meta[name="robots"] while preserving any
     * other directives such as noarchive.
     *
     * @param array $data TPL_METAHEADER_OUTPUT event data
     * @param string $value e.g. 'noindex,nofollow' or 'noindex,follow'
     * @return void
     */
    protected function setRobotsMeta(array &$data, string $value): void
    {
        $base = explode(',', $value);
        $found = false;
        foreach ($data['meta'] ?? [] as $key => $meta) {
            if (($meta['name'] ?? '') !== 'robots') continue;

            // keep any other directive, e.g. noarchive
            $directives = array_map(trim(...), explode(',', $meta['content'] ?? ''));
            $directives = array_diff($directives, ['', 'index', 'follow', 'noindex', 'nofollow']);
            $data['meta'][$key]['content'] = implode(',', [...$base, ...$directives]);
            $found = true;
        }
        if (!$found) {
            $data['meta'][] = ['name' => 'robots', 'content' => $value];
        }
    }

    /**
     * Is the client a robot?
     *
     * Matches the User-Agent against the useragents setting, the same way DokuWiki applies its
     * regex settings. Adding ?isrobot404=1 to a URL simulates a robot for testing.
     *
     * @return bool
     */
    public function isRobot(): bool
    {
        global $INPUT;

        if ($INPUT->get->bool('isrobot404')) return true;

        $pattern = (string)$this->getConf('useragents');
        $rawAgent = $INPUT->server->str('HTTP_USER_AGENT');
        if ($pattern === '' || $rawAgent === '') return false;

        $agent = function_exists('mb_strcut')
            ? mb_strcut($rawAgent, 0, self::MAX_USER_AGENT_BYTES, 'UTF-8')
            : substr($rawAgent, 0, self::MAX_USER_AGENT_BYTES);
        if (function_exists('mb_scrub')) {
            $agent = mb_scrub($agent, 'UTF-8');
        }
        if ($agent === '') return false;

        $cacheKey = hash('sha256', $pattern . "\0" . $agent);
        if (array_key_exists($cacheKey, $this->robotCache)) {
            return $this->robotCache[$cacheKey];
        }

        $matched = @preg_match('/' . $pattern . '/ui', $agent);
        if ($matched === false) {
            if (@preg_match('/' . $pattern . '/ui', '') === false) {
                Logger::error('robot404: invalid useragents regular expression', $pattern);
                $result = false;
            } else {
                // Retry without /u when a client sends invalid UTF-8 and mbstring is unavailable
                $retry = @preg_match('/' . $pattern . '/i', $agent);
                $result = $retry === 1;
            }
        } else {
            $result = $matched === 1;
        }

        if (count($this->robotCache) >= 32) {
            array_shift($this->robotCache);
        }
        $this->robotCache[$cacheKey] = $result;
        return $result;
    }

    /**
     * Is the current page hidden (hidepages) and should hidden pages be refused?
     *
     * @return bool
     */
    public function isHiddenPage(): bool
    {
        global $ID;

        return $this->getConf('hiddenpages') && isHiddenPage($ID);
    }

    /**
     * May the current user not read the current page (or the namespace it lives in)?
     *
     * Always false unless the aclpages setting is enabled.
     *
     * @return bool
     */
    public function isAclPage(): bool
    {
        global $ID, $INFO;

        if (!$this->getConf('aclpages')) return false;

        // Reuse pageinfo()'s perm only outside detail.php (where mediainfo() overwrites
        // $INFO['perm'] with the root namespace ACL) and only when $INFO matches $ID.
        if (
            !defined('DOKU_MEDIADETAIL')
            && is_array($INFO)
            && array_key_exists('perm', $INFO)
            && ($INFO['id'] ?? $ID) === $ID
        ) {
            $perm = $INFO['perm'];
        } else {
            $perm = auth_quickaclcheck((string)$ID);
        }
        return $perm < AUTH_READ;
    }

    /**
     * Is the action disabled in DokuWiki or disallowed for robots by this plugin?
     *
     * @param string $act action name
     * @return bool
     */
    public function isDisallowedAction(string $act): bool
    {
        if (!actionOK($act)) return true;

        $disallowed = array_map(trim(...), explode(',', (string)$this->getConf('disableactions')));
        return in_array($act, $disallowed, true);
    }

    /**
     * Would a robot have been refused the current request?
     *
     * @return bool
     */
    protected function isRefusedToRobots(): bool
    {
        global $ACT;

        // pages the visitor may not read are left out: they get a 404 already (and aclresponse=notfound
        // would be given away by a header that real missing pages do not get)
        // a disabled action falls back to "show", so also check the action that was asked for
        return $this->isHiddenPage()
            || $this->isDisallowedAction(act_clean($ACT))
            || $this->isDisallowedAction($this->requestedAction())
            || ($this->isOldRevisionRequest() && $this->isDisallowedAction('revisions'));
    }

    /**
     * Is the request asking for a historical attic revision (?rev= or ?at=)?
     *
     * @return bool
     */
    protected function isOldRevisionRequest(): bool
    {
        global $REV, $DATE_AT, $INPUT;

        return !empty($REV)
            || !empty($DATE_AT)
            || $INPUT->int('rev') !== 0
            || trim($INPUT->str('at')) !== '';
    }

    /**
     * The action the client asked for, picked from the request the same way doku.php does
     *
     * @return string
     */
    protected function requestedAction(): string
    {
        global $INPUT;

        if ($INPUT->server->has('HTTP_X_DOKUWIKI_DO')) {
            return act_clean($INPUT->server->str('HTTP_X_DOKUWIKI_DO'));
        }
        if ($INPUT->str('idx', '', true) !== '') return 'index';
        return act_clean($INPUT->param('do'));
    }

    /**
     * Merge 'User-Agent' into a list of "Name: Value" headers without clobbering existing Vary tokens.
     *
     * @param string[] $headers
     * @return void
     */
    private function mergeVaryHeaderList(array &$headers): void
    {
        foreach ($headers as $idx => $hdr) {
            if (stripos($hdr, 'Vary:') !== 0) continue;
            $val = trim(substr($hdr, 5));
            $headers[$idx] = 'Vary: ' . $this->appendVaryToken($val, 'User-Agent');
            return;
        }
        $headers[] = 'Vary: User-Agent';
    }

    /**
     * Merge 'User-Agent' into an associative header map without clobbering existing Vary tokens.
     *
     * @param array<string, string> $headers
     * @return void
     */
    private function mergeVaryHeaderMap(array &$headers): void
    {
        foreach ($headers as $name => $val) {
            if (strcasecmp($name, 'Vary') !== 0) continue;
            $headers[$name] = $this->appendVaryToken((string)$val, 'User-Agent');
            return;
        }
        $headers['Vary'] = 'User-Agent';
    }

    /**
     * Append a token to a comma-separated Vary header value unless already present (or '*').
     */
    private function appendVaryToken(string $existing, string $token): string
    {
        $parts = array_values(array_filter(array_map(trim(...), explode(',', $existing)), static fn($v) => $v !== ''));
        foreach ($parts as $part) {
            if ($part === '*' || strcasecmp($part, $token) === 0) {
                return implode(', ', $parts);
            }
        }
        $parts[] = $token;
        return implode(', ', $parts);
    }

    /** Emit a Vary header including User-Agent, merging any previously queued Vary header. */
    protected function sendVaryUserAgent(): void
    {
        $existing = '';
        if (function_exists('headers_list')) {
            foreach (headers_list() as $hdr) {
                if (stripos($hdr, 'Vary:') === 0) {
                    $existing = trim(substr($hdr, 5));
                }
            }
        }
        $this->sendHeader('Vary: ' . $this->appendVaryToken($existing, 'User-Agent'));
    }

    /** Testable seam for emitting an HTTP status code. */
    protected function sendStatus(int $status): void
    {
        if (!headers_sent()) {
            http_status($status);
        }
    }

    /** Testable seam for emitting a single HTTP response header. */
    protected function sendHeader(string $header): void
    {
        if (!headers_sent()) {
            header($header);
        }
    }

    /** Testable seam for ending a refused request. */
    protected function terminate(): void
    {
        exit;
    }
}
