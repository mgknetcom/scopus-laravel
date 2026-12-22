<?php

use Mgknetcom\Scopus\Jobs\ScopusProfileJob;

arch('no debugging leftovers')
    ->expect(['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'error_log'])
    ->not->toBeUsed();

arch('data objects are immutable')
    ->expect('Mgknetcom\Scopus\Data')
    ->toBeReadonly()
    ->toBeFinal();

arch('contracts are interfaces')
    ->expect('Mgknetcom\Scopus\Contracts')
    ->toBeInterfaces();

arch('enums are string-backed')
    ->expect('Mgknetcom\Scopus\Enums')
    ->toBeStringBackedEnums();

arch('exceptions are runtime exceptions')
    ->expect('Mgknetcom\Scopus\Exceptions')
    ->toExtend(RuntimeException::class);

arch('events carry no behaviour of their own')
    ->expect('Mgknetcom\Scopus\Events')
    ->toBeFinal()
    ->toHaveConstructor();

arch('the core never depends on the optional Filament integration')
    ->expect('Filament')
    ->toOnlyBeUsedIn([
        'Mgknetcom\Scopus\Filament',
        'Mgknetcom\Scopus\ScopusPlugin',
    ]);

arch('queued jobs share the profile job base')
    ->expect('Mgknetcom\Scopus\Jobs')
    ->classes()
    ->toExtend(ScopusProfileJob::class)
    ->ignoring(ScopusProfileJob::class);
