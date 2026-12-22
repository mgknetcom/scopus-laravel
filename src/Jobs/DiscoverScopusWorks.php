<?php

namespace Mgknetcom\Scopus\Jobs;

use Mgknetcom\Scopus\Models\ScopusProfile;
use Mgknetcom\Scopus\Services\ScopusIntegration;

final class DiscoverScopusWorks extends ScopusProfileJob
{
    public int $timeout = 900;

    protected function overlapKey(): string
    {
        return 'scopus-discovery';
    }

    protected function run(ScopusIntegration $integration, ScopusProfile $profile): void
    {
        $integration->discover($profile);
    }
}
