<?php

namespace Mgknetcom\Scopus\Jobs;

use Mgknetcom\Scopus\Models\ScopusProfile;
use Mgknetcom\Scopus\Services\ScopusIntegration;

final class SyncScopusProfile extends ScopusProfileJob
{
    public int $timeout = 60;

    protected function overlapKey(): string
    {
        return 'scopus-profile';
    }

    protected function run(ScopusIntegration $integration, ScopusProfile $profile): void
    {
        $integration->syncProfile($profile);
    }
}
