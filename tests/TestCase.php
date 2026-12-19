<?php

namespace Tests;

use App\Business\Cache\L1Store;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The in-process cache is static and outlives each test's app; a
        // cached driver profile from an earlier test (same user id after the
        // database refresh) must not leak into the next one.
        L1Store::flushMemory();
    }
}
