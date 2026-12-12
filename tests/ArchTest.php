<?php

arch('it will not use debugging functions')
    ->expect(['dd', 'dump', 'ray'])
    ->each->not->toBeUsed();

// LaraKube Cloud and the LaraKube CLI both use these rules, so they must not
// depend on either app's code.
arch('it uses no app code')
    ->expect('LaraKube\AppSchema')
    ->not->toUse('App');
