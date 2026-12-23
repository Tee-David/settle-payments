<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // A fresh random key for each test, so no key is ever written into the repository.
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        // A test that forgets to fake a provider fails instead of calling the real API.
        Http::preventStrayRequests();
    }
}
