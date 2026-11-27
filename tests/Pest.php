<?php

declare(strict_types=1);

use Brain\Monkey;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| No framework to boot. WordPress functions are stubbed with Brain Monkey,
| and Mockery's expectations count as assertions. The storage is a real
| Flysystem local adapter in a temporary directory: nothing is mocked that
| the package owns. The stand-in for WP-CLI comes from tests/bootstrap.php
| (the unit suite only).
|
*/

pest()->beforeEach(function (): void {
    Monkey\setUp();
    Monkey\Functions\stubTranslationFunctions();
    // A single site: the module's folder is the root of the library. A test of a network stubs it again.
    Monkey\Functions\when('wp_get_upload_dir')->justReturn(['basedir' => 'pollora://uploads']);
})->afterEach(function (): void {
    if ($container = Mockery::getContainer()) {
        $this->addToAssertionCount($container->mockery_getExpectationCount());
    }

    Monkey\tearDown();
})->in('Unit');
