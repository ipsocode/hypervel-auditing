<?php

declare(strict_types=1);

namespace Ipsocode\Auditing\Listeners;

use Hypervel\Support\Facades\Config;
use Ipsocode\Auditing\Events\AuditCustom;
use Ipsocode\Auditing\Facades\Auditor;

class RecordCustomAudit
{
    public function handle(AuditCustom $event): void
    {
        // @phpstan-ignore hypervel.untypedConfigRead (any truthy value counts)
        if (! Config::get('auditing.enabled')) {
            return;
        }

        Auditor::execute($event->model);
    }
}
