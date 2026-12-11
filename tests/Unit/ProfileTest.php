<?php

declare(strict_types=1);

use EdgePerf\Optimizer;
use EdgePerf\Profile\BeaconReport;
use EdgePerf\Profile\InvalidReport;
use EdgePerf\Profile\Profile;
use EdgePerf\Profile\ProfileStore;
use EdgePerf\Profile\Recorder;
use EdgePerf\Profile\WriteBudget;
use EdgePerf\Settings;

describe('BeaconReport', function () {
    it('accepts a valid report', function () {
        $r = BeaconReport::fromArray(['v' => 1, 'path' => '/news/', 'vc' => 'm', 'lcp' => 'hero-3f731132.webp', 'off' => 86]);
        expect([$r->path, $r->viewport, $r->lcp, $r->offset])->toBe(['/news/', 'm', 'hero-3f731132.webp', 86]);
    });

    it('accepts percent-encoded non-ASCII slugs', function () {
        expect(BeaconReport::fromArray(['v' => 1, 'path' => '/not%C3%ADcias/', 'vc' => 'm', 'lcp' => ''])->path)->toBe('/not%C3%ADcias/');
    });

    it('accepts "not an image" as an empty LCP', function () {
        expect(BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'd', 'lcp' => ''])->lcp)->toBe('');
    });

    it('rejects anything unexpected', function (mixed $payload) {
        BeaconReport::fromArray($payload);
    })->throws(InvalidReport::class)->with([
        'not an array' => ['x'],
        'wrong version' => [['v' => 2, 'path' => '/', 'vc' => 'm', 'off' => 1]],
        'relative path' => [['v' => 1, 'path' => 'news', 'vc' => 'm', 'off' => 1]],
        'markup in path' => [['v' => 1, 'path' => '/"><script>', 'vc' => 'm', 'off' => 1]],
        'long path' => [['v' => 1, 'path' => '/' . str_repeat('a', 200), 'vc' => 'm', 'off' => 1]],
        'bad viewport' => [['v' => 1, 'path' => '/', 'vc' => 'x', 'off' => 1]],
        'path in file name' => [['v' => 1, 'path' => '/', 'vc' => 'm', 'lcp' => '../x.webp']],
        'not an image' => [['v' => 1, 'path' => '/', 'vc' => 'm', 'lcp' => 'x.php']],
        'offset as string' => [['v' => 1, 'path' => '/', 'vc' => 'm', 'off' => '86']],
        'offset too large' => [['v' => 1, 'path' => '/', 'vc' => 'm', 'off' => 401]],
        'empty' => [['v' => 1, 'path' => '/', 'vc' => 'm']],
        'dot segment' => [['v' => 1, 'path' => '/../../', 'vc' => 'm', 'lcp' => 'a.webp']],
        'trailing dot segment' => [['v' => 1, 'path' => '/a/..', 'vc' => 'm', 'lcp' => 'a.webp']],
        'empty segment' => [['v' => 1, 'path' => '//evil.test/x', 'vc' => 'm', 'lcp' => 'a.webp']],
        'escaped dots' => [['v' => 1, 'path' => '/%2e%2e/', 'vc' => 'm', 'lcp' => 'a.webp']],
        'escaped slash' => [['v' => 1, 'path' => '/a%2F..', 'vc' => 'm', 'lcp' => 'a.webp']],
        'broken escape' => [['v' => 1, 'path' => '/a%zz', 'vc' => 'm', 'lcp' => 'a.webp']],
        'query in path' => [['v' => 1, 'path' => '/a?x=1', 'vc' => 'm', 'lcp' => 'a.webp']],
        'font with markup' => [['v' => 1, 'path' => '/', 'vc' => 'd', 'fonts' => [['f' => 'A";}body{x', 'w' => '400', 's' => 'normal', 'sa' => 90, 'a' => 100, 'd' => 30]]]],
        'font size out of range' => [['v' => 1, 'path' => '/', 'vc' => 'd', 'fonts' => [['f' => 'A', 'w' => '400', 's' => 'normal', 'sa' => 900, 'a' => 100, 'd' => 30]]]],
        'font weight' => [['v' => 1, 'path' => '/', 'vc' => 'd', 'fonts' => [['f' => 'A', 'w' => 'bolder', 's' => 'normal', 'sa' => 90, 'a' => 100, 'd' => 30]]]],
        'too many fonts' => [['v' => 1, 'path' => '/', 'vc' => 'd', 'fonts' => array_fill(0, 17, ['f' => 'A', 'w' => '400', 's' => 'normal', 'sa' => 90, 'a' => 100, 'd' => 30])]],
    ]);
});

describe('Profile', function () {
    $report = fn(array $extra) => BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'm'] + $extra);

    it('uses the median offset of the last samples', function () use ($report) {
        $p = Profile::empty();
        foreach ([86, 86, 300, 86, 98] as $off) {
            $p->record($report(['off' => $off]), 0);
        }
        expect($p->offset('m'))->toBe(86);
        expect($p->offset('d'))->toBeNull();
    });

    it('stores LCP per viewport class and skips unchanged fresh reports', function () use ($report) {
        $p = Profile::empty();
        expect($p->record($report(['lcp' => 'a.webp']), 100))->toBeTrue();
        expect($p->record($report(['lcp' => 'a.webp']), 200))->toBeFalse();
        expect($p->record(BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'd', 'lcp' => 'b.webp']), 300))->toBeTrue();
        expect([$p->lcp('/', 'm'), $p->lcp('/', 'd')])->toBe(['a.webp', 'b.webp']);
    });

    it('asks only for what is missing or stale', function () use ($report) {
        $p = Profile::empty();
        expect($p->needs('/', true, 0))->toBe(['lcp:m', 'lcp:d', 'font:d', 'off:m', 'off:d']);
        $p->record($report(['lcp' => 'a.webp']), 0);
        $p->record(BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'd', 'fonts' => [['f' => 'A', 'w' => '400', 's' => 'normal', 'sa' => 90, 'a' => 100, 'd' => 30]]]), 0);
        expect($p->needs('/', false, 10))->toBe(['lcp:d']);
        expect($p->needs('/', false, Profile::STALE_AFTER + 1))->toBe(['lcp:m', 'lcp:d', 'font:d']);
    });

    it('keeps median font metrics from desktop reports only', function () {
        $p = Profile::empty();
        $font = fn(float $sa) => ['f' => 'Sofia Sans', 'w' => '700', 's' => 'normal', 'sa' => $sa, 'a' => 149.18, 'd' => 49.73];
        foreach ([60.33, 60.1, 99.0] as $sa) {
            $p->record(BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'd', 'fonts' => [$font($sa)]]), 0);
        }
        $p->record(BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'm', 'fonts' => [$font(70.0)]]), 0);
        $p->record(BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'd', 'fonts' => [$font(140.0)]]), 0); // outlier: ignored
        $p->record(BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'd', 'fonts' => [$font(140.0)]]), 0);
        expect($p->fonts())->toBe([['family' => 'Sofia Sans', 'weight' => '700', 'style' => 'normal', 'size' => 60.33, 'ascent' => 149.18, 'descent' => 49.73]]);
    });

    it('caps the number of pages, dropping the least recently updated', function () {
        $p = Profile::empty();
        for ($i = 0; $i <= Profile::MAX_PAGES; $i++) {
            $p->record(BeaconReport::fromArray(['v' => 1, 'path' => '/p' . $i, 'vc' => 'm', 'lcp' => 'x.webp']), $i);
        }
        expect(count($p->toArray()['pages']))->toBe(Profile::MAX_PAGES);
        expect($p->lcp('/p0', 'm'))->toBeNull();
        expect($p->lcp('/p' . Profile::MAX_PAGES, 'm'))->toBe('x.webp');
    });

    it('round-trips and ignores malformed stored data', function () use ($report) {
        $p = Profile::empty();
        $p->record($report(['lcp' => 'a.webp', 'off' => 80]), 5);
        expect(Profile::fromArray($p->toArray())->toArray())->toBe($p->toArray());
        expect(Profile::fromArray(['offsets' => ['m' => ['x', 3]], 'pages' => ['/' => ['m' => ['lcp' => 1]]]])->toArray())
            ->toBe(['offsets' => ['m' => [3], 'd' => []], 'pages' => [], 'fonts' => []]);
    });
});

final class MemoryStore implements ProfileStore
{
    public int $saves = 0;

    /** @var array<string, mixed> */
    public array $data = [];

    public function load(): Profile
    {
        return Profile::fromArray($this->data);
    }

    public function save(Profile $profile): void
    {
        $this->saves++;
        $this->data = $profile->toArray();
    }
}

final class FixedBudget implements WriteBudget
{
    public function __construct(private int $left) {}

    public function take(): bool
    {
        return $this->left-- > 0;
    }
}

describe('Recorder', function () {
    it('stores valid reports, skips unchanged ones and stops at the budget', function () {
        $store = new MemoryStore();
        $recorder = new Recorder($store, new FixedBudget(2));
        $payload = ['v' => 1, 'path' => '/', 'vc' => 'm', 'lcp' => 'a.webp'];
        expect($recorder->record($payload, 0)->status)->toBe('stored');
        expect($recorder->record($payload, 1)->status)->toBe('unchanged');
        expect($recorder->record($payload, 2)->status)->toBe('over budget');
        expect($store->saves)->toBe(1);
    });

    it('says which cached pages a report made stale', function () {
        $recorder = new Recorder(new MemoryStore(), new FixedBudget(20));
        $lcp = $recorder->record(['v' => 1, 'path' => '/a', 'vc' => 'm', 'lcp' => 'a.webp'], 0);
        expect([$lcp->purgeAll, $lcp->purgePath])->toBe([false, '/a']);

        $first = $recorder->record(['v' => 1, 'path' => '/a', 'vc' => 'm', 'off' => 80], 0);
        expect($first->purgeAll)->toBeTrue();
        $recorder->record(['v' => 1, 'path' => '/a', 'vc' => 'm', 'off' => 80], 0);
        $third = $recorder->record(['v' => 1, 'path' => '/a', 'vc' => 'm', 'off' => 80], 0);
        expect($third->purgeAll)->toBeTrue(); // enough samples: cached pages must stop asking
        $fourth = $recorder->record(['v' => 1, 'path' => '/a', 'vc' => 'm', 'off' => 80], 0);
        expect([$fourth->status, $fourth->purgeAll, $fourth->purgePath])->toBe(['stored', false, null]);

        $font = fn(float $sa) => ['v' => 1, 'path' => '/a', 'vc' => 'd', 'fonts' => [['f' => 'A', 'w' => '400', 's' => 'normal', 'sa' => $sa, 'a' => 100, 'd' => 30]]];
        expect($recorder->record($font(90.0), 0)->purgeAll)->toBeTrue();
        expect($recorder->record($font(90.2), 0)->purgeAll)->toBeFalse(); // sub-percent jitter
    });

    it('validates before spending budget', function () {
        $recorder = new Recorder(new MemoryStore(), new FixedBudget(0));
        $recorder->record(['v' => 1, 'path' => 'x', 'vc' => 'm', 'off' => 1], 0);
    })->throws(InvalidReport::class);
});

describe('Optimizer', function () {
    $page = fn(string $main) => '<html><head><script src="/t/uikit.min.js"></script><script src="/t/theme.js"></script></head>'
        . '<body><div class="tm-page">' . $main . '</div></body></html>';
    $profile = function (array $offsets = [], array $lcp = []): Profile {
        $p = Profile::empty();
        foreach ($offsets as $vc => $off) {
            $p->record(BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => $vc, 'off' => $off]), 0);
        }
        foreach ($lcp as $vc => $file) {
            $p->record(BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => $vc, 'lcp' => $file]), 0);
        }

        return $p;
    };

    it('defers and pre-initialises a page without offset-dependent heights', function () use ($page, $profile) {
        $o = new Optimizer(new Settings(), $profile(), '/wp-json/edgeperf/v1/beacon');
        $out = $o->process($page('<div uk-grid></div>'), '/', 0);
        expect($out)->toContain('<script defer data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false" src="/t/uikit.min.js">')
            ->toContain('<style id="edgeperf-preinit">')
            ->toContain('<div class="uk-grid" uk-grid>')
            ->toContain('id="edgeperf-beacon"')
            ->toContain('data-needs="lcp:m lcp:d font:d"');
    });

    it('keeps UIkit render-blocking until the header offset is known for both classes', function () use ($page, $profile) {
        $html = $page('<div uk-height-viewport="offset-top: true;"></div>');
        $o = new Optimizer(new Settings(), $profile(['m' => 86]), '/b');
        $out = $o->process($html, '/', 0);
        expect($out)->not->toContain('<script defer')->not->toContain('edgeperf-preinit');
        expect($o->report['defer_blocked'])->toBe('header offset not learned yet');
        expect($out)->toContain('data-needs="lcp:m lcp:d font:d off:m off:d"');

        $o = new Optimizer(new Settings(), $profile(['m' => 86, 'd' => 98]), '/b');
        expect($o->process($html, '/', 0))->toContain('--edgeperf-offset:86px')->toContain('--edgeperf-offset:98px')
            ->toContain('min-height:calc(100vh - var(--edgeperf-offset))');
    });

    it('applies the learned LCP and stops asking for it', function () use ($page, $profile) {
        $o = new Optimizer(new Settings(fontFallback: false), $profile([], ['m' => 'a.webp', 'd' => '']), '/b');
        $out = $o->process($page('<img src="/c/a.webp"><img src="/c/b.webp">'), '/', 0);
        expect($out)->toContain('<img fetchpriority="high" loading="eager" data-no-lazy="1" src="/c/a.webp">')
            ->toContain('<img loading="lazy" src="/c/b.webp">')
            ->not->toContain('edgeperf-beacon');
    });

    it('leaves non-YOOtheme pages and the customizer preview alone', function () use ($page, $profile) {
        $o = new Optimizer(new Settings(), $profile(), '/b');
        $plain = '<html><head><script src="/uikit.min.js"></script></head><body>x</body></html>';
        expect($o->process($plain, '/', 0))->toBe($plain);
        $customizer = str_replace('<head>', '<head><link data-preview="diff">', $page(''));
        expect($o->process($customizer, '/', 0))->toBe($customizer);
    });

    it('respects the switches', function () use ($page, $profile) {
        $o = new Optimizer(new Settings(defer: false, beacon: false), $profile(), '/b');
        $html = $page('<div uk-grid></div>');
        expect($o->process($html, '/', 0))->toBe($html);
    });
});
