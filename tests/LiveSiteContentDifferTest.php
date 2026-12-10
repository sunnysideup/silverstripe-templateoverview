<?php

declare(strict_types=1);

use SilverStripe\Dev\SapphireTest;
use Sunnysideup\TemplateOverview\Api\LiveSiteContentDiffer;
use Sunnysideup\TemplateOverview\Api\LiveSiteDifferenceCollector;

/**
 * @internal
 * @coversNothing
 */
class LiveSiteContentDifferTest extends SapphireTest
{
    protected $usesDatabase = false;

    private const HOSTS = ['http://my.test', 'https://live.test'];

    public function testIgnoresNoise(): void
    {
        $mySite = '<html><head><!-- a --><link rel="stylesheet" href="http://my.test/a.css?m=1"></head><body>
            <input type="hidden" name="SecurityID" value="abc">   <div class="x">  Hello   world </div>
            <a href="http://my.test/about/" nonce="123">About</a></body></html>';
        $live = '<html><head><!-- b --><link rel="stylesheet" href="https://live.test/a.css?m=2"></head><body>
            <input type="hidden" name="SecurityID" value="xyz"><div class="x">Hello world</div>
            <a href="https://live.test/about/" nonce="456">About</a></body></html>';

        $this->assertSame([], LiveSiteContentDiffer::singleton()->diffHtml($mySite, $live, self::HOSTS));
    }

    public function testFindsMeaningfulHtmlAndInlineJsDifferences(): void
    {
        $mySite = '<body><p>Only mine</p><script>var a = 1;</script></body>';
        $live = '<body><script>var a = 2;</script></body>';
        $differences = LiveSiteContentDiffer::singleton()->diffHtml($mySite, $live, self::HOSTS);
        $texts = array_column($differences, 'text');

        $this->assertContains('Only mine', $texts);
        $this->assertContains('var a = 1;', $texts);
        $this->assertContains('var a = 2;', $texts);
    }

    public function testSameDifferenceHasSameKeyOnDifferentPages(): void
    {
        $differ = LiveSiteContentDiffer::singleton();
        $one = $differ->diffHtml('<body><p>Page one</p></body>', '<body><p>Page one</p><div>Banner</div></body>', []);
        $two = $differ->diffHtml('<body><p>Page two</p></body>', '<body><p>Page two</p><div>Banner</div></body>', []);
        $this->assertSame(array_column($one, 'key'), array_column($two, 'key'));

        $collector = LiveSiteDifferenceCollector::create();
        $collector->add('/one/', ['status' => 'different', 'summary' => '', 'differences' => $one]);
        $collector->add('/two/', ['status' => 'different', 'summary' => '', 'differences' => $two]);
        $this->assertCount(2, $collector->getGrouped());
        $this->assertCount(2, $collector->getGrouped()[0]['links']);
    }

    public function testIgnoresUrlEncodedHosts(): void
    {
        $mySite = '<a href="https://www.facebook.com/sharer/sharer.php?u=http%3A%2F%2Fmy.test%2Fabout">Share</a>';
        $live = '<a href="https://www.facebook.com/sharer/sharer.php?u=https%3A%2F%2Flive.test%2Fabout">Share</a>';
        $this->assertSame([], LiveSiteContentDiffer::singleton()->diffHtml($mySite, $live, self::HOSTS));

        $different = '<a href="https://www.facebook.com/sharer/sharer.php?u=https%3A%2F%2Flive.test%2Fother">Share</a>';
        $this->assertCount(2, LiveSiteContentDiffer::singleton()->diffHtml($mySite, $different, self::HOSTS));
    }

    public function testDifferentCodeFileIsReportedAsOneLineWithoutExamples(): void
    {
        $differences = LiveSiteContentDiffer::singleton()->diffCode(
            "a{margin:0}\nb{color:red}",
            "a{margin:1px}\nb{color:blue}",
            'css',
            '/dist/main.css'
        );

        $this->assertCount(1, $differences);
        $this->assertStringStartsWith('File is different: 4 differences', $differences[0]['text']);
        $this->assertStringNotContainsString('shown below', $differences[0]['text']);
    }

    public function testSameCodeFileHasNoDifferences(): void
    {
        $this->assertSame([], LiveSiteContentDiffer::singleton()->diffCode('a{margin:0}', 'a{margin:0}', 'css', '/dist/main.css'));
    }

    public function testCssIsComparedPerRule(): void
    {
        $differences = LiveSiteContentDiffer::singleton()->diffCode(
            "body{color:red}\n/* x */ a{margin:0}",
            'body{color:red} a{margin:1px}',
            'css',
            '/x.css'
        );
        $this->assertSame(['a{margin:0}', 'a{margin:1px}'], array_column($differences, 'text'));
    }

    public function testIgnoresMarkupThatMeansTheSame(): void
    {
        $mySite = '<body><a class="b a" href="/x" title="It\'s">Fish &amp; chips</a><script async src="/a.js"></script>
            <script type="application/ld+json">{"name":"A & B","list":[1,2]}</script><script>var s = "\u0026";</script></body>';
        $live = '<body><a href="/x" class="a  b" title="It&#039;s" >Fish & chips</a><script src="/a.js" async=""
            type="text/javascript"></script>
            <script type="application/ld+json">{"list":[1,2],"name":"A \u0026 B"}</script><script>var s = "&";</script></body>';

        $this->assertSame([], LiveSiteContentDiffer::singleton()->diffHtml($mySite, $live, []));
    }

    public function testIgnoresCloudflareChanges(): void
    {
        $mySite = '<body><script src="/a.js"></script><a href="mailto:me@example.test">me@example.test</a></body>';
        // "me@example.test" scrambled the way Cloudflare does it, with key 0x42
        $hex = '42';
        foreach (str_split('me@example.test') as $char) {
            $hex .= sprintf('%02x', ord($char) ^ 0x42);
        }

        $live = '<body><script type="4ec69b655f9a905327f70358-text/javascript" src="/a.js"></script>
            <script src="/cdn-cgi/scripts/abc/cloudflare-static/rocket-loader.min.js" data-cf-settings="x-|49" defer></script>
            <a href="/cdn-cgi/l/email-protection#' . $hex . '"><span class="__cf_email__" data-cfemail="' . $hex . '">[email&#160;protected]</span></a></body>';

        $this->assertSame([], LiveSiteContentDiffer::singleton()->diffHtml($mySite, $live, []));
    }

    public function testRealAttributeAndJsonChangesAreFound(): void
    {
        $differ = LiveSiteContentDiffer::singleton();
        $this->assertNotSame([], $differ->diffHtml('<a href="/x">A</a>', '<a href="/y">A</a>', []));
        $this->assertNotSame([], $differ->diffHtml(
            '<script type="application/ld+json">{"name":"A"}</script>',
            '<script type="application/ld+json">{"name":"B"}</script>',
            []
        ));
    }
}
