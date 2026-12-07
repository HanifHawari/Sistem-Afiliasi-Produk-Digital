<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Test tidak boleh menyentuh file unggahan asli di storage/app. DatabaseSeeder menghapus file
        // yang tidak dirujuk database; bila dijalankan test pada database test tanpa disk palsu, unggahan
        // di lingkungan pengembangan ikut terhapus (temuan T14-1).
        Storage::fake('local');
        Storage::fake('public');
    }
}
