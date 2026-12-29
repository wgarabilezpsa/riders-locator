<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        // Laravel runs RefreshDatabase and DatabaseTruncation inside parent::setUp().
        TestDatabase::verify($app);
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        return $app;
    }
}
