<?php

namespace dokuwiki\plugin\robot404\test;

use action_plugin_robot404;
use dokuwiki\Extension\Event;
use DokuWikiTest;
use TestRequest;
use TestResponse;

/**
 * Tests for the action component of the robot404 plugin
 *
 * Requests that a robot gets refused end the script, so they cannot run here; they
 * are covered by docker/smoke.sh. Status codes and headers are only visible with
 * Xdebug loaded, which the docker test service provides.
 *
 * @group plugin_robot404
 * @group plugins
 */
class ActionTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['robot404'];

    protected const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) '
        . 'Chrome/129.0.0.0 Safari/537.36';
    protected const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    /** @inheritDoc */
    public function setUp(): void
    {
        parent::setUp();
        global $conf;
        $conf['indexdelay'] = 0; // so regular pages are announced as index,follow
        $conf['hidepages'] = '^:hidden:';
    }

    /**
     * A fresh plugin instance, so it picks up the configuration set by the test
     *
     * @param array $config plugin settings to override
     * @return action_plugin_robot404
     */
    protected function plugin(array $config = []): action_plugin_robot404
    {
        global $conf;
        $conf['plugin']['robot404'] = $config;
        return new action_plugin_robot404();
    }

    /**
     * Run a request against doku.php
     *
     * @param string $query query string, without the leading '?'
     * @param string $agent User-Agent header to send
     * @param array $config plugin settings to override
     * @return TestResponse
     */
    protected function request(string $query, string $agent = self::BROWSER, array $config = []): TestResponse
    {
        global $conf;
        $conf['plugin']['robot404'] = $config;
        // the instance handling the events has its settings loaded already, which replacing them above
        // stripped of the defaults; merge them back in
        plugin_load('action', 'robot404')->loadConfig();
        $request = new TestRequest();
        $request->setServer('HTTP_USER_AGENT', $agent);
        return $request->get([], '/doku.php?' . $query);
    }

    /**
     * @return array[] [User-Agent, expected]
     */
    public static function provideUserAgents(): array
    {
        return [
            'Googlebot' => [self::GOOGLEBOT, true],
            'Bingbot' => ['Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)', true],
            'AdSense' => ['Mediapartners-Google', true],
            'Yahoo Slurp' => ['Mozilla/5.0 (compatible; Yahoo! Slurp; http://help.yahoo.com/help/us/ysearch/slurp)', true],
            'Baidu' => ['Mozilla/5.0 (compatible; Baiduspider/2.0; +http://www.baidu.com/search/spider.html)', true],
            'GPTBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2', true],
            'Chrome' => [self::BROWSER, false],
            'Firefox' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:131.0) Gecko/20100101 Firefox/131.0', false],
            'none' => ['', false],
        ];
    }

    /**
     * @dataProvider provideUserAgents
     */
    public function testIsRobotByUserAgent(string $agent, bool $expected): void
    {
        global $INPUT;
        $INPUT->server->set('HTTP_USER_AGENT', $agent);

        $this->assertSame($expected, $this->plugin()->isRobot());
    }

    public function testIsRobotWithConfiguredUserAgents(): void
    {
        global $INPUT;
        $plugin = $this->plugin(['useragents' => '^curl\/|MyCrawler']);

        $INPUT->server->set('HTTP_USER_AGENT', 'curl/8.10.1');
        $this->assertTrue($plugin->isRobot());

        $INPUT->server->set('HTTP_USER_AGENT', 'Mozilla/5.0 (compatible; mycrawler/1.0)');
        $this->assertTrue($plugin->isRobot(), 'matching is case insensitive');

        $INPUT->server->set('HTTP_USER_AGENT', self::GOOGLEBOT);
        $this->assertFalse($plugin->isRobot(), 'the default list is replaced');
    }

    public function testEmptyUserAgentsMatchesNobody(): void
    {
        global $INPUT;
        $INPUT->server->set('HTTP_USER_AGENT', self::GOOGLEBOT);

        $this->assertFalse($this->plugin(['useragents' => ''])->isRobot());
    }

    public function testIsRobotByParameter(): void
    {
        global $INPUT;
        $INPUT->server->set('HTTP_USER_AGENT', self::BROWSER);
        $INPUT->get->set('isrobot404', '1');

        $this->assertTrue($this->plugin()->isRobot());

        // POST parameter alone must not trigger robot mode
        $INPUT->get->remove('isrobot404');
        $INPUT->post->set('isrobot404', '1');
        $this->assertFalse($this->plugin()->isRobot());
        $INPUT->post->remove('isrobot404');
    }

    public function testIsDisallowedAction(): void
    {
        global $conf;
        $plugin = $this->plugin();

        $this->assertTrue($plugin->isDisallowedAction('login'));
        $this->assertTrue($plugin->isDisallowedAction('diff'));
        $this->assertTrue($plugin->isDisallowedAction('export_raw'));
        $this->assertFalse($plugin->isDisallowedAction('show'));
        $this->assertFalse($plugin->isDisallowedAction('export_xhtml'));

        $conf['disableactions'] = 'export_xhtml';
        $this->assertTrue($plugin->isDisallowedAction('export_xhtml'), 'disabled in DokuWiki');
    }

    public function testIsDisallowedActionKnowsActionsDokuWikiCannotOffer(): void
    {
        global $conf;
        $plugin = $this->plugin(['disableactions' => '']);
        $this->assertFalse($plugin->isDisallowedAction('register'));

        $conf['openregister'] = 0;
        $this->assertTrue($plugin->isDisallowedAction('register'));
    }

    public function testIsHiddenPage(): void
    {
        global $ID;

        $ID = 'hidden:page';
        $this->assertTrue($this->plugin()->isHiddenPage());
        $this->assertFalse($this->plugin(['hiddenpages' => 0])->isHiddenPage());

        $ID = 'wiki:syntax';
        $this->assertFalse($this->plugin()->isHiddenPage());
    }

    public function testIsAclPage(): void
    {
        global $ID, $INPUT, $USERINFO, $conf;

        // _test/conf/acl.auth.php: "private:*  @ALL  0"
        $ID = 'private:page';
        $this->assertTrue($this->plugin()->isAclPage());
        $this->assertFalse($this->plugin(['aclpages' => 0])->isAclPage());

        $ID = 'private:';
        $this->assertTrue($this->plugin()->isAclPage(), 'namespace');

        $ID = 'wiki:syntax';
        $this->assertFalse($this->plugin()->isAclPage());

        $ID = 'private:page';
        $INPUT->server->set('REMOTE_USER', 'testuser'); // the superuser in _test/conf/local.php
        $USERINFO = ['grps' => ['admin']];
        $this->assertFalse($this->plugin()->isAclPage(), 'user may read');

        $INPUT->server->remove('REMOTE_USER');
        $conf['useacl'] = 0;
        $this->assertFalse($this->plugin()->isAclPage(), 'ACL disabled');
    }

    public function testRegularPageIsShownToRobots(): void
    {
        // a refused robot would have ended the test run here
        $response = $this->request('id=wiki:syntax', self::GOOGLEBOT);

        $this->assertSame('index,follow', $response->queryHTML('meta[name="robots"]')->attr('content'));
    }

    /**
     * @requires function xdebug_get_headers
     */
    public function testRegularPageGetsNoStatusOrHeader(): void
    {
        $response = $this->request('id=wiki:syntax', self::GOOGLEBOT);

        $this->assertNull($response->getStatusCode());
        $this->assertSame([], $response->getHeader('X-Robots-Tag'));
    }

    /**
     * @requires function xdebug_get_headers
     */
    public function testUnreadablePageIs404ForVisitors(): void
    {
        $response = $this->request('id=private:page');

        $this->assertEquals(404, $response->getStatusCode());
        $this->assertSame(1, $response->queryHTML('#dw__login')->count(), 'login form is still offered');
        $this->assertSame([], $response->getHeader('X-Robots-Tag'), 'the 404 says enough');
    }

    /**
     * aclresponse=notfound: the content is exactly what DokuWiki shows for a page that does not exist
     */
    public function testUnreadablePageLooksMissingWithNotfound(): void
    {
        saveWikiText('private:existing', '====== Top secret heading ======', 'test');
        $config = ['aclresponse' => 'notfound'];
        $missing = $this->request('id=wiki:nosuchpage', self::BROWSER, $config);
        $expected = $missing->queryHTML('div.page')->html();
        $this->assertStringContainsString('This topic does not exist yet', $expected);

        foreach (['private:existing', 'private:nosuchpage'] as $id) {
            $response = $this->request("id=$id", self::BROWSER, $config);

            $this->assertSame($expected, $response->queryHTML('div.page')->html(), $id);
            $this->assertStringNotContainsString('dw__login', $response->getContent(), $id);
            $this->assertStringNotContainsString('Top secret', $response->getContent(), $id);
        }
    }

    /**
     * @return array[] [aclresponse]
     */
    public static function provideHtmlAclResponses(): array
    {
        return [
            'denied' => ['denied'],
            'notfound' => ['notfound'],
        ];
    }

    /**
     * With useheading, DokuWiki names a page by its first heading in the <title>
     *
     * @dataProvider provideHtmlAclResponses
     */
    public function testUnreadablePageHeadingIsNotShown(string $aclresponse): void
    {
        global $conf;
        $conf['useheading'] = 1;
        $config = ['aclresponse' => $aclresponse];
        $wikiTitle = ' [' . strip_tags($conf['title']) . ']';

        saveWikiText('wiki:titled', '====== Public heading ======', 'test');
        $readable = $this->request('id=wiki:titled', self::BROWSER, $config);
        $this->assertSame('Public heading' . $wikiTitle, $readable->queryHTML('title')->text());

        saveWikiText('private:existing', '====== Top secret heading ======', 'test');
        $response = $this->request('id=private:existing', self::BROWSER, $config);
        $this->assertSame('private:existing' . $wikiTitle, $response->queryHTML('title')->text());
        $this->assertStringNotContainsString('Top secret', $response->getContent());
    }

    /**
     * @requires function xdebug_get_headers
     */
    public function testUnreadablePageIs404WithNotfound(): void
    {
        $response = $this->request('id=private:page', self::BROWSER, ['aclresponse' => 'notfound']);

        $this->assertEquals(404, $response->getStatusCode());
        $this->assertSame([], $response->getHeader('X-Robots-Tag'));
    }

    /**
     * @requires function xdebug_get_headers
     */
    public function testUnreadablePageKeepsStatusWithoutAclpages(): void
    {
        $response = $this->request('id=private:page', self::BROWSER, ['aclpages' => 0]);

        $this->assertNull($response->getStatusCode());
        $this->assertSame(1, $response->queryHTML('#dw__login')->count());
    }

    /**
     * @requires function xdebug_get_headers
     */
    public function testHiddenPageIsMarkedNoindexForVisitors(): void
    {
        saveWikiText('hidden:page', 'hidden', 'test');
        $response = $this->request('id=hidden:page');

        $this->assertNull($response->getStatusCode());
        // DokuWiki itself already sends noindex,nofollow for hidden pages, only the header is the plugin's
        $this->assertSame('noindex,nofollow', $response->queryHTML('meta[name="robots"]')->attr('content'));
        $this->assertSame('X-Robots-Tag: noindex,nofollow', $response->getHeader('X-Robots-Tag'));
    }

    /**
     * A disabled action falls back to "show", which DokuWiki would announce as index,follow
     *
     * @requires function xdebug_get_headers
     */
    public function testDisabledActionIsMarkedNoindexForVisitors(): void
    {
        global $conf;
        $conf['disableactions'] = 'backlink';
        $response = $this->request('id=wiki:syntax&do=backlink', self::BROWSER, ['disableactions' => '']);

        $this->assertSame('noindex,nofollow', $response->queryHTML('meta[name="robots"]')->attr('content'));
        $this->assertSame('X-Robots-Tag: noindex,nofollow', $response->getHeader('X-Robots-Tag'));
    }

    /**
     * doku.php also takes the action from the idx parameter, not only from do
     */
    public function testDisabledIndexByIdxIsMarkedNoindexForVisitors(): void
    {
        global $conf;
        $conf['disableactions'] = 'index';
        $response = $this->request('id=wiki:syntax&idx=wiki', self::BROWSER, ['disableactions' => '']);

        $this->assertSame('noindex,nofollow', $response->queryHTML('meta[name="robots"]')->attr('content'));
    }

    public function testRobotsMetaKeepsOtherDirectives(): void
    {
        global $ID;
        $ID = 'hidden:page';
        $data = ['meta' => [['name' => 'robots', 'content' => 'index,follow,noarchive']]];
        $event = new Event('TPL_METAHEADER_OUTPUT', $data);

        $this->plugin()->handleMetaheaderOutput($event, null);

        $this->assertSame('noindex,nofollow,noarchive', $event->data['meta'][0]['content']);
    }

    public function testAuthNoneActionsHideUnreadableTitleAndExistence(): void
    {
        global $conf;
        $conf['useheading'] = 1;
        saveWikiText('private:existing', '====== Top secret heading ======', 'test');

        foreach (['denied', 'notfound', 'plain'] as $aclresponse) {
            foreach (['backlink', 'recent', 'login'] as $act) {
                $response = $this->request("id=private:existing&do=$act", self::BROWSER, ['aclresponse' => $aclresponse]);
                $this->assertStringNotContainsString(
                    'Top secret',
                    $response->getContent(),
                    "leaked heading on do=$act ($aclresponse)"
                );
                $this->assertStringContainsString(
                    'notFound',
                    (string)$response->queryHTML('#dokuwiki__top')->attr('class'),
                    "leaked existence via missing notFound class on do=$act ($aclresponse)"
                );
            }
        }
    }

    public function testUnreadableAncestorHeadingHiddenInYouAreHere(): void
    {
        global $conf;
        $conf['useheading'] = 1;
        $conf['youarehere'] = 1;
        saveWikiText('private:start', '====== Secret NS ======', 'test');
        saveWikiText('private:sub:page', '====== Secret Leaf ======', 'test');

        foreach (['denied', 'notfound'] as $aclresponse) {
            $response = $this->request('id=private:sub:page', self::BROWSER, ['aclresponse' => $aclresponse]);
            $this->assertStringNotContainsString('Secret NS', $response->getContent(), $aclresponse);
            $this->assertStringNotContainsString('Secret Leaf', $response->getContent(), $aclresponse);
        }

        // On-disk metadata must remain untouched for authorized readers (fresh request cache)
        unset($GLOBALS['cache_metadata']['private:start'], $GLOBALS['cache_metadata']['private:sub:page']);
        $this->assertSame('Secret NS', p_read_metadata('private:start', false)['current']['title'] ?? null);
        $this->assertSame('Secret Leaf', p_read_metadata('private:sub:page', false)['current']['title'] ?? null);
    }

    public function testUnreadableRootStartHeadingHiddenInYouAreHere(): void
    {
        global $conf, $AUTH_ACL;
        $conf['useheading'] = 1;
        $conf['youarehere'] = 1;
        saveWikiText('start', '====== Secret Root ======', 'test');
        saveWikiText('public:child', '====== Public Child ======', 'test');

        $origAcl = $AUTH_ACL;
        $AUTH_ACL = [
            "*               @ALL          0\n",
            "public:*        @ALL          1\n",
        ];
        try {
            $response = $this->request('id=public:child', self::BROWSER, ['aclresponse' => 'denied']);
            $this->assertStringContainsString('Public Child', $response->getContent());
            $this->assertStringNotContainsString('Secret Root', $response->getContent());
        } finally {
            $AUTH_ACL = $origAcl;
        }
    }

    public function testNotfoundOnlyRewritesJsinfoActNotOtherInlineScripts(): void
    {
        global $ACT, $ID, $INFO;
        $ACT = 'denied';
        $ID = 'private:existing';
        $INFO = ['perm' => AUTH_NONE, 'exists' => false];

        $data = [
            'meta' => [['name' => 'robots', 'content' => 'noindex,nofollow']],
            'script' => [
                ['_data' => 'var JSINFO = {"id":"private:existing","ACT":"denied"};'],
                ['_data' => 'var OTHER = {"ACT":"denied"};'],
            ],
        ];
        $this->plugin(['aclresponse' => 'notfound'])->handleMetaheaderOutput(
            new Event('TPL_METAHEADER_OUTPUT', $data),
            null
        );
        $this->assertSame('var JSINFO = {"id":"private:existing","ACT":"show"};', $data['script'][0]['_data']);
        $this->assertSame('var OTHER = {"ACT":"denied"};', $data['script'][1]['_data']);
    }

    public function testNotfoundNormalizesRobotsMetaAndJsinfoAct(): void
    {
        saveWikiText('private:existing', '====== Top secret heading ======', 'test');
        $response = $this->request('id=private:existing', self::BROWSER, ['aclresponse' => 'notfound']);

        $this->assertSame('noindex,follow', $response->queryHTML('meta[name="robots"]')->attr('content'));
        $this->assertStringContainsString('"ACT":"show"', $response->getContent());
        $this->assertStringNotContainsString('"ACT":"denied"', $response->getContent());
        $this->assertStringContainsString(
            'notFound',
            (string)$response->queryHTML('#dokuwiki__top')->attr('class')
        );
    }

    /**
     * A testable plugin instance that captures status codes, headers, and exit calls
     * instead of terminating PHPUnit.
     */
    protected function testablePlugin(array $config = []): action_plugin_robot404
    {
        global $conf;
        $conf['plugin']['robot404'] = $config;
        return new class extends action_plugin_robot404 {
            public ?int $capturedStatus = null;
            /** @var string[] */
            public array $capturedHeaders = [];
            public bool $terminated = false;

            public function getPluginName(): string
            {
                return 'robot404';
            }

            protected function sendStatus(int $status): void
            {
                $this->capturedStatus = $status;
            }

            protected function sendHeader(string $header): void
            {
                $this->capturedHeaders[] = $header;
            }

            protected function terminate(): void
            {
                $this->terminated = true;
            }
        };
    }

    public function testDetailStartedRefusesRobotsOnDisallowedOrAclOrHiddenOrRev(): void
    {
        global $INPUT, $IMG, $ID, $REV, $INFO;

        $cases = [
            'disallowed media' => ['wiki:dokuwiki-128.png', 'wiki:syntax', 0, []],
            'acl media' => ['private:secret.png', 'wiki:syntax', 0, ['disableactions' => '']],
            'hidden page' => ['wiki:dokuwiki-128.png', 'hidden:page', 0, ['disableactions' => '']],
            'old media rev' => ['wiki:dokuwiki-128.png', 'wiki:syntax', 1700000000, ['disableactions' => 'revisions']],
        ];

        foreach ($cases as $label => [$img, $id, $rev, $cfg]) {
            $INPUT->server->set('HTTP_USER_AGENT', self::GOOGLEBOT);
            $IMG = $img;
            $ID = $id;
            $REV = $rev;
            $INFO = ['perm' => auth_quickaclcheck($id), 'exists' => true];

            $plugin = $this->testablePlugin($cfg);
            $tmp = [];
            $plugin->handleDetailStarted(new Event('DETAIL_STARTED', $tmp), null);

            $this->assertSame(404, $plugin->capturedStatus, $label);
            $this->assertTrue($plugin->terminated, $label);
            $this->assertContains('Vary: User-Agent', $plugin->capturedHeaders, $label);
            $this->assertContains('Cache-Control: private, no-store', $plugin->capturedHeaders, $label);
        }
    }

    public function testDetailStartedReturns404AndNoindexForVisitorsOnDeniedMedia(): void
    {
        global $INPUT, $IMG, $ID, $REV, $INFO;

        $INPUT->server->set('HTTP_USER_AGENT', self::BROWSER);
        $IMG = 'private:secret.png';
        $ID = 'wiki:syntax';
        $REV = 0;
        $INFO = ['perm' => AUTH_READ, 'exists' => true];

        $plugin = $this->testablePlugin(['aclresponse' => 'denied', 'disableactions' => '']);
        $tmp = [];
        $plugin->handleDetailStarted(new Event('DETAIL_STARTED', $tmp), null);
        $this->assertSame(404, $plugin->capturedStatus);
        $this->assertFalse($plugin->terminated);
        $this->assertContains('Vary: User-Agent', $plugin->capturedHeaders);
        $this->assertContains('Cache-Control: private, no-store', $plugin->capturedHeaders);

        // Metaheader output on denied detail page must override detail.php's index,follow
        $meta = ['meta' => [['name' => 'robots', 'content' => 'index,follow']]];
        $plugin->handleMetaheaderOutput(new Event('TPL_METAHEADER_OUTPUT', $meta), null);
        $this->assertSame('noindex,nofollow', $meta['meta'][0]['content']);

        // aclresponse=plain terminates immediately with bare 404
        $plain = $this->testablePlugin(['aclresponse' => 'plain', 'disableactions' => '']);
        $plain->handleDetailStarted(new Event('DETAIL_STARTED', $tmp), null);
        $this->assertSame(404, $plain->capturedStatus);
        $this->assertTrue($plain->terminated);
    }

    public function testDetailStartedWithPublicMediaAndPrivateIdHidesPageTitleWithout404(): void
    {
        global $INPUT, $IMG, $ID, $REV, $INFO, $NS, $conf;

        $conf['useheading'] = 1;
        saveWikiText('private:existing', '====== Secret Detail Page ======', 'test');
        unset($GLOBALS['cache_metadata']['private:existing']);

        $INPUT->server->set('HTTP_USER_AGENT', self::BROWSER);
        $IMG = 'wiki:dokuwiki-128.png';
        $ID = 'private:existing';
        $REV = 0;
        $NS = '';
        // Reproduces real lib/exe/detail.php:20 where mediainfo() overwrites $INFO['perm']
        // with root namespace perm (AUTH_READ on public-root wikis)!
        $INFO = array_merge(pageinfo(), mediainfo());
        $this->assertGreaterThanOrEqual(AUTH_READ, $INFO['perm'], 'precondition: mediainfo overwrote perm');

        $plugin = $this->testablePlugin(['disableactions' => '']);
        $tmp = [];
        $plugin->handleDetailStarted(new Event('DETAIL_STARTED', $tmp), null);

        $this->assertNull($plugin->capturedStatus);
        $this->assertFalse($plugin->terminated);
        $this->assertFalse($INFO['exists']);
        $this->assertNull(p_get_first_heading('private:existing'));

        // Singleton reset check: a subsequent doku.php request on the same plugin instance
        // must NOT inherit detailDenied / detailRefusedToRobots from the prior detail.php hit.
        $ID = 'wiki:syntax';
        $INFO = ['perm' => AUTH_READ, 'exists' => true];
        $act = 'show';
        $plugin->handleActPreprocess(new Event('ACTION_ACT_PREPROCESS', $act), null);
        $meta = ['meta' => [['name' => 'robots', 'content' => 'index,follow']]];
        $plugin->handleMetaheaderOutput(new Event('TPL_METAHEADER_OUTPUT', $meta), null);
        $this->assertSame('index,follow', $meta['meta'][0]['content']);
    }

    public function testVaryHeaderMergesInsteadOfClobberingAndExportSetsCacheHeaders(): void
    {
        global $ACT, $ID, $INFO, $INPUT;

        $INPUT->server->set('HTTP_USER_AGENT', self::BROWSER);
        $ACT = 'login';
        $ID = 'wiki:syntax';
        $INFO = ['perm' => AUTH_READ, 'exists' => true];

        // Existing Vary header must be merged, not duplicated/clobbered
        $headers = ['Vary: Accept-Language'];
        $this->plugin()->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertContains('Vary: Accept-Language, User-Agent', $headers);
        $this->assertNotContains('Vary: User-Agent', $headers);

        // Export postprocess for disallowed export_raw sets X-Robots-Tag, Vary, Cache-Control
        $ACT = 'export_raw';
        $exportData = [
            'id' => 'wiki:syntax',
            'mode' => 'raw',
            'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Vary' => 'Accept-Encoding'],
            'output' => 'raw wiki text',
        ];
        $this->plugin()->handleExportPostprocess(new Event('ACTION_EXPORT_POSTPROCESS', $exportData), null);
        $this->assertSame('noindex,nofollow', $exportData['headers']['X-Robots-Tag'] ?? null);
        $this->assertSame('Accept-Encoding, User-Agent', $exportData['headers']['Vary'] ?? null);
        $this->assertSame('private, no-store', $exportData['headers']['Cache-Control'] ?? null);
    }

    public function testVaryAndCacheControlHeadersOnUaDependentAndAclResponses(): void
    {
        global $ACT, $ID, $INFO, $INPUT;

        $INPUT->server->set('HTTP_USER_AGENT', self::BROWSER);

        // Normal public indexable page gets neither X-Robots-Tag nor no-store
        $ACT = 'show';
        $ID = 'wiki:syntax';
        $INFO = ['perm' => AUTH_READ, 'exists' => true];
        $headers = [];
        $this->plugin()->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame([], $headers);

        // Robot-refused action (login) gets X-Robots-Tag, Vary: User-Agent, and private, no-store
        $ACT = 'login';
        $headers = [];
        $this->plugin()->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertContains('X-Robots-Tag: noindex,nofollow', $headers);
        $this->assertContains('Vary: User-Agent', $headers);
        $this->assertContains('Cache-Control: private, no-store', $headers);

        // ACL-denied page gets Vary: User-Agent and private, no-store (still no X-Robots-Tag)
        $ACT = 'denied';
        $ID = 'private:page';
        $INFO = ['perm' => AUTH_NONE, 'exists' => false];
        $headers = [];
        $this->plugin()->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertNotContains('X-Robots-Tag: noindex,nofollow', $headers);
        $this->assertContains('Vary: User-Agent', $headers);
        $this->assertContains('Cache-Control: private, no-store', $headers);

        // feed.php when rss is disallowed: robot gets 404 + Vary + no-store; browser gets Vary
        $feedOpts = [];
        $INPUT->server->set('HTTP_USER_AGENT', self::GOOGLEBOT);
        $botFeed = $this->testablePlugin(['disableactions' => 'rss']);
        $botFeed->handleFeedOptsPostprocess(new Event('FEED_OPTS_POSTPROCESS', $feedOpts), null);
        $this->assertSame(404, $botFeed->capturedStatus);
        $this->assertTrue($botFeed->terminated);
        $this->assertContains('Vary: User-Agent', $botFeed->capturedHeaders);
        $this->assertContains('Cache-Control: private, no-store', $botFeed->capturedHeaders);

        $INPUT->server->set('HTTP_USER_AGENT', self::BROWSER);
        $browserFeed = $this->testablePlugin(['disableactions' => 'rss']);
        $browserFeed->handleFeedOptsPostprocess(new Event('FEED_OPTS_POSTPROCESS', $feedOpts), null);
        $this->assertNull($browserFeed->capturedStatus);
        $this->assertFalse($browserFeed->terminated);
        $this->assertContains('Vary: User-Agent', $browserFeed->capturedHeaders);
        $this->assertContains('Cache-Control: private, no-store', $browserFeed->capturedHeaders);
    }

    public function testDirectRevAndAtRequestsRefusedToRobotsAndNoindexedForVisitors(): void
    {
        global $INPUT, $ID, $INFO, $ACT, $REV, $DATE_AT;

        $ID = 'wiki:syntax';
        $INFO = ['perm' => AUTH_READ, 'exists' => true];
        $ACT = 'show';

        // Robot with ?rev=1700000000 gets 404 when revisions is disallowed
        $INPUT->server->set('HTTP_USER_AGENT', self::GOOGLEBOT);
        $REV = 1700000000;
        $DATE_AT = '';
        $INPUT->set('rev', '1700000000');
        $INPUT->remove('at');
        $bot = $this->testablePlugin();
        $act = 'show';
        $bot->handleActPreprocess(new Event('ACTION_ACT_PREPROCESS', $act), null);
        $this->assertSame(404, $bot->capturedStatus);
        $this->assertTrue($bot->terminated);

        // Robot with ?at=2025-01-01 gets 404
        $REV = 0;
        $DATE_AT = '2025-01-01';
        $INPUT->remove('rev');
        $INPUT->set('at', '2025-01-01');
        $botAt = $this->testablePlugin();
        $act = 'show';
        $botAt->handleActPreprocess(new Event('ACTION_ACT_PREPROCESS', $act), null);
        $this->assertSame(404, $botAt->capturedStatus);
        $this->assertTrue($botAt->terminated);

        // Robot with ?rev=0 (no old revision) is NOT refused
        $REV = 0;
        $DATE_AT = '';
        $INPUT->set('rev', '0');
        $INPUT->remove('at');
        $botNormal = $this->testablePlugin();
        $act = 'show';
        $botNormal->handleActPreprocess(new Event('ACTION_ACT_PREPROCESS', $act), null);
        $this->assertNull($botNormal->capturedStatus);
        $this->assertFalse($botNormal->terminated);

        // Robot with ?rev=-1 is treated consistently as an old-revision request
        $REV = 0;
        $INPUT->set('rev', '-1');
        $botNeg = $this->testablePlugin();
        $act = 'show';
        $botNeg->handleActPreprocess(new Event('ACTION_ACT_PREPROCESS', $act), null);
        $this->assertSame(404, $botNeg->capturedStatus);
        $this->assertTrue($botNeg->terminated);

        // Browser with ?rev=1700000000 gets X-Robots-Tag and noindex,nofollow
        $INPUT->server->set('HTTP_USER_AGENT', self::BROWSER);
        $REV = 1700000000;
        $INPUT->set('rev', '1700000000');
        $headers = [];
        $this->plugin()->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertContains('X-Robots-Tag: noindex,nofollow', $headers);
        $this->assertContains('Vary: User-Agent', $headers);

        $REV = 0;
        $DATE_AT = '';
        $INPUT->remove('rev');
        $INPUT->remove('at');
    }

    public function testIsRobotHandlesMalformedRegexWithoutWarning(): void
    {
        global $INPUT;
        $INPUT->server->set('HTTP_USER_AGENT', self::GOOGLEBOT);

        $plugin = $this->plugin(['useragents' => 'bad(regex/with/slash']);
        $this->assertFalse($plugin->isRobot());
    }

    public function testIsRobotHandlesInvalidUtf8AndMultibyteTruncationWithoutBypass(): void
    {
        global $INPUT;
        $plugin = $this->plugin();

        // Raw invalid UTF-8 byte in UA must NOT cause /u failure -> bot bypass
        $INPUT->server->set('HTTP_USER_AGENT', "Googlebot\xff/2.1");
        $this->assertTrue($plugin->isRobot());

        // Multibyte UTF-8 character straddling byte 1024 must NOT split mid-char and break /u
        $multiByte = 'Googlebot ' . str_repeat("\xc3\xa9", 510) . 'a' . "\xc3\xa9" . 'tail';
        $INPUT->server->set('HTTP_USER_AGENT', $multiByte);
        $this->assertTrue($plugin->isRobot());
    }

    public function testIsRobotCapsUserAgentLength(): void
    {
        global $INPUT;
        $plugin = $this->plugin();

        $INPUT->server->set('HTTP_USER_AGENT', str_repeat('a', 2000) . 'Googlebot');
        $this->assertFalse($plugin->isRobot(), 'UA beyond 1024 bytes must be truncated before matching');

        $INPUT->server->set('HTTP_USER_AGENT', str_repeat('a', 1000) . 'Googlebot');
        $this->assertTrue($plugin->isRobot(), 'UA within 1024 bytes still matches');
    }

    public function testIsRobotMemoizesAndInvalidatesOnInputChange(): void
    {
        global $INPUT;
        $plugin = $this->plugin();

        $INPUT->server->set('HTTP_USER_AGENT', self::GOOGLEBOT);
        $this->assertTrue($plugin->isRobot());
        $this->assertTrue($plugin->isRobot());

        $INPUT->server->set('HTTP_USER_AGENT', self::BROWSER);
        $this->assertFalse($plugin->isRobot());

        $INPUT->get->set('isrobot404', '1');
        $this->assertTrue($plugin->isRobot());
        $INPUT->get->remove('isrobot404');

        $prop = new \ReflectionProperty(action_plugin_robot404::class, 'robotCache');
        $cache = $prop->getValue($plugin);
        $this->assertIsArray($cache);
        $this->assertGreaterThanOrEqual(2, count($cache));
    }
}
