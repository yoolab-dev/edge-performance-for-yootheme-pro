<?php

declare(strict_types=1);

use EdgePerf\BeaconEndpoint;
use EdgePerf\Profile\Recorder;
use EdgePerf\Stylesheets;

describe('BeaconEndpoint', function () {
    it('maps reports to HTTP statuses', function () {
        $recorder = new Recorder(new MemoryStore(), new FixedBudget(1));
        $ok = json_encode(['v' => 1, 'path' => '/', 'vc' => 'm', 'lcp' => 'a.webp']);
        expect(BeaconEndpoint::handle(str_repeat(' ', 5000), $recorder, 0)['status'])->toBe(413);
        expect(BeaconEndpoint::handle('{"v":2}', $recorder, 0))->toMatchArray(['status' => 400]);
        $stored = BeaconEndpoint::handle((string) $ok, $recorder, 0);
        expect([$stored['status'], $stored['result']?->purgePath])->toBe([204, '/']);
        expect(BeaconEndpoint::handle((string) $ok, $recorder, 1)['status'])->toBe(429);
    });
});

describe('Stylesheets', function () {
    beforeEach(function () {
        $this->dir = sys_get_temp_dir() . '/edgeperf-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/site/css', 0o755, true);
        file_put_contents($this->dir . '/site/css/theme.css', 'a{}');
        file_put_contents($this->dir . '/secret.css', 'x{}');
    });
    afterEach(function () {
        exec('rm -rf ' . escapeshellarg($this->dir));
    });

    it('reads only CSS inside the root', function () {
        $read = Stylesheets::reader($this->dir . '/site');
        expect($read('/css/theme.css'))->toBe('a{}');
        expect($read('/../secret.css'))->toBeNull();
        expect($read('/css/missing.css'))->toBeNull();
    });

    it('publishes content-addressed copies and cleans up unused ones', function () {
        $publish = Stylesheets::publisher($this->dir . '/pub', 'https://e.test/pub');
        expect($publish('../../x', 'a{}'))->toBeNull();
        expect($publish('0123456789abcdef', 'a{}'))->toBe('https://e.test/pub/theme-0123456789abcdef.css');
        expect(file_get_contents($this->dir . '/pub/theme-0123456789abcdef.css'))->toBe('a{}');
        touch($this->dir . '/pub/theme-0123456789abcdef.css', time() - Stylesheets::RETAIN - 10);
        file_put_contents($this->dir . '/pub/other.txt', '');
        expect(Stylesheets::cleanup($this->dir . '/pub', time()))->toBe(1);
        expect(is_file($this->dir . '/pub/other.txt'))->toBeTrue();
    });

    it('stops publishing at MAX_COPIES and keeps existing copies', function () {
        $publish = Stylesheets::publisher($this->dir . '/pub', '/pub');
        for ($i = 0; $i < Stylesheets::MAX_COPIES; $i++) {
            expect($publish(sprintf('%016x', $i), 'a{}'))->not->toBeNull();
        }
        expect($publish('ffffffffffffffff', 'b{}'))->toBeNull();
        expect($publish(sprintf('%016x', 0), 'a{}'))->toBe('/pub/theme-0000000000000000.css'); // existing still served
        expect(count(glob($this->dir . '/pub/theme-*.css') ?: []))->toBe(Stylesheets::MAX_COPIES);
    });
});
