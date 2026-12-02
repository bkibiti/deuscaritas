<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    /**
     * Send private uploads to a throwaway folder. Attachments are written with plain file
     * operations, so the app's folder setting has to follow the fake disk.
     */
    protected function fakePrivateStorage(): void
    {
        Storage::fake('local');

        config(['filesystems.disks.local.root' => Storage::disk('local')->path('')]);
    }
}
