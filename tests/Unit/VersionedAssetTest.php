<?php

namespace Tests\Unit;

use Tests\TestCase;

class VersionedAssetTest extends TestCase
{
    public function test_versioned_asset_appends_filemtime_query_string(): void
    {
        $path = 'assets/css/member-wallet.css';
        $fullPath = public_path($path);
        $this->assertFileExists($fullPath);

        $url = versioned_asset($path);
        $mtime = (string) filemtime($fullPath);

        $this->assertStringContainsString('/assets/css/member-wallet.css?v='.$mtime, $url);
        $this->assertSame($url, versioned_asset($path));
    }

    public function test_versioned_asset_returns_plain_asset_url_when_file_is_missing(): void
    {
        $url = versioned_asset('assets/css/does-not-exist.css');

        $this->assertStringContainsString('/assets/css/does-not-exist.css', $url);
        $this->assertStringNotContainsString('?v=', $url);
    }
}
