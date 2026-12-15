<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Feature tests run on real MySQL and Redis (compose services); unit tests are plain PHP.
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
